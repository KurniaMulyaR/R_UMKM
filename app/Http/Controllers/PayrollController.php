<?php

namespace App\Http\Controllers;

use App\Models\AccountingPeriod;
use App\Support\AdvanceLedger;
use App\Support\CsvDownload;
use App\Support\PayrollCalculator;
use App\Support\PayrollRates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PayrollController extends Controller
{
    /** @var array<string, array{0: string, 1: string}> */
    private const REMIT_KINDS = ['bpjs_kesehatan' => ['2021', 'Hutang BPJS Kesehatan'], 'bpjs_ketenagakerjaan' => ['2022', 'Hutang BPJS Ketenagakerjaan'], 'pph21' => ['2023', 'Hutang PPh 21']];

    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $runs = DB::table('payroll_runs')->where('tenant_id', $tenant->id)->orderByDesc('period_key')->get()->map(function ($run) {
            $run->employee_count = DB::table('payroll_items')->where('payroll_run_id', $run->id)->count();

            return $run;
        });
        $activeCount = DB::table('employees')->where('tenant_id', $tenant->id)->where('status', 'active')->count();

        return view('payroll.index', compact('runs', 'activeCount'));
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        if (DB::table('payroll_runs')->where('tenant_id', $tenant->id)->where('period_key', $data['period'])->exists()) {
            throw ValidationException::withMessages(['period' => 'Payroll periode ini sudah dibuat.']);
        }        $employees = DB::table('employees')->where('tenant_id', $tenant->id)->where('status', 'active')->orderBy('name')->get();
        if ($employees->isEmpty()) {
            throw ValidationException::withMessages(['period' => 'Belum ada karyawan aktif.']);
        }        $runId = (string) Str::uuid();
        DB::transaction(function () use ($tenant, $outlet, $data, $employees, $runId) {
            DB::table('payroll_runs')->insert(['id' => $runId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'period_key' => $data['period'], 'status' => 'draft', 'total_net' => 0,                'created_by_user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
            foreach ($employees as $employee) {
                $gross = round((float) $employee->base_salary + (float) $employee->fixed_allowance, 2);
                $advance = AdvanceLedger::suggestedDeduction($tenant->id, $employee->id, $gross);
                $net = round($gross - $advance, 2);
                DB::table('payroll_items')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'payroll_run_id' => $runId, 'employee_id' => $employee->id, 'employee_name' => $employee->name,                    'position' => $employee->position, 'base_salary' => $employee->base_salary, 'allowance' => $employee->fixed_allowance, 'bonus' => 0, 'deduction' => 0, 'advance_deduction' => $advance,                    'net_pay' => $net, 'created_at' => now(), 'updated_at' => now()]);
            }
            PayrollCalculator::recalculate($tenant, $runId);
        });

        return redirect()->route('payroll.show', $runId)->with('success', 'Draft payroll dibuat. Isi bonus/potongan lalu posting.');
    }

    public function show(Request $request, string $id): View
    {
        $tenant = $request->attributes->get('tenant');
        $run = $this->findRun($tenant->id, $id);
        $items = DB::table('payroll_items')->where('payroll_run_id', $id)->orderBy('employee_name')->get();

        $outstanding = [];
        if ($run->status === 'draft') {
            foreach ($items as $item) {
                $outstanding[$item->employee_id] = AdvanceLedger::outstanding($tenant->id, $item->employee_id);
            }
        }

        $settings = PayrollCalculator::settings($tenant);
        $rates = PayrollRates::all();
        $liabilities = PayrollCalculator::liabilities($id);
        $remittances = DB::table('payroll_remittances')->where('payroll_run_id', $id)->get()->keyBy('kind');
        $dueDates = [];
        foreach (self::REMIT_KINDS as $kind => $account) {
            $dueDates[$kind] = Carbon::createFromFormat('Y-m-d', $run->period_key.'-01')->addMonthNoOverflow()->day((int) ($rates['due_day'][$kind] ?? 10))->toDateString();
        }
        $belowMinimum = $settings['umk'] > 0 ? $items->filter(fn ($item) => (float) $item->base_salary < $settings['umk'])->pluck('employee_name')->all() : [];

        return view('payroll.show', compact('run', 'items', 'outstanding', 'settings', 'liabilities', 'remittances', 'dueDates', 'belowMinimum'));
    }

    public function updateItems(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $run = $this->findRun($tenant->id, $id);
        $this->assertStatus($run, 'draft', 'Payroll yang sudah diposting tidak bisa diubah.');
        $data = $request->validate(['items' => ['required', 'array'], 'items.*.bonus' => ['nullable', 'numeric', 'min:0', 'max:99999999999999'],            'items.*.deduction' => ['nullable', 'numeric', 'min:0', 'max:99999999999999'], 'items.*.advance' => ['nullable', 'numeric', 'min:0', 'max:99999999999999'], 'items.*.pph21' => ['nullable', 'numeric', 'min:0', 'max:99999999999999'], 'items.*.notes' => ['nullable', 'string', 'max:255']]);
        DB::transaction(function () use ($tenant, $id, $data) {
            foreach (DB::table('payroll_items')->where('payroll_run_id', $id)->get() as $item) {
                $row = $data['items'][$item->id] ?? [];
                $bonus = round((float) ($row['bonus'] ?? 0), 2);
                $deduction = round((float) ($row['deduction'] ?? 0), 2);
                $gross = (float) $item->base_salary + (float) $item->allowance + $bonus;
                $advance = round((float) ($row['advance'] ?? 0), 2);
                if ($advance > AdvanceLedger::outstanding($tenant->id, $item->employee_id)) {
                    throw ValidationException::withMessages(['items' => 'Potongan kasbon '.$item->employee_name.' melebihi sisa kasbonnya.']);
                }
                if ($deduction + $advance > $gross) {
                    throw ValidationException::withMessages(['items' => 'Potongan '.$item->employee_name.' melebihi penghasilan.']);
                }
                $values = ['bonus' => $bonus, 'deduction' => $deduction, 'advance_deduction' => $advance, 'notes' => $row['notes'] ?? null, 'updated_at' => now()];
                if (array_key_exists('pph21', $row)) {
                    $values['pph21_override'] = ($row['pph21'] ?? '') === '' ? null : round((float) $row['pph21'], 2);
                }
                DB::table('payroll_items')->where('id', $item->id)->update($values);
            }
            PayrollCalculator::recalculate($tenant, $id);
        });

        return back()->with('success', 'Rincian payroll disimpan.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $run = $this->findRun($tenant->id, $id);
        $this->assertStatus($run, 'draft', 'Hanya draft yang bisa dihapus.');
        DB::table('payroll_runs')->where('id', $id)->delete();

        return redirect()->route('payroll.index')->with('success', 'Draft payroll dihapus.');
    }

    /**
     * Posting: Dr Gaji & upah (6010) sebesar gaji kotor setelah bonus dan potongan, Dr Beban BPJS perusahaan (6011);
     * Cr Hutang Gaji (2020) sebesar gaji bersih, Cr Piutang Karyawan (1250) sebesar potongan kasbon,
     * Cr Hutang BPJS Kesehatan (2021), Hutang BPJS Ketenagakerjaan (2022), dan Hutang PPh 21 (2023).
     */
    public function post(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        DB::transaction(function () use ($tenant, $outlet, $id) {
            $run = DB::table('payroll_runs')->where('tenant_id', $tenant->id)->where('id', $id)->lockForUpdate()->first();
            abort_unless($run !== null, 404);
            $this->assertStatus($run, 'draft', 'Payroll ini sudah diposting.');
            PayrollCalculator::recalculate($tenant, $id);
            $items = DB::table('payroll_items')->where('payroll_run_id', $id)->get();
            $total = round((float) $items->sum('net_pay'), 2);
            $advanceTotal = round((float) $items->sum('advance_deduction'), 2);
            if ($total <= 0) {
                throw ValidationException::withMessages(['payroll' => 'Total gaji bersih nol; tidak ada yang diposting.']);
            }
            foreach ($items->where('advance_deduction', '>', 0) as $item) {
                if ((float) $item->advance_deduction > AdvanceLedger::outstanding($tenant->id, $item->employee_id) + 0.001) {
                    throw ValidationException::withMessages(['payroll' => 'Potongan kasbon '.$item->employee_name.' melebihi sisa kasbonnya. Simpan ulang rincian payroll.']);
                }
            }
            $now = now($tenant->timezone);
            $entryDate = Carbon::createFromFormat('Y-m-d', $run->period_key.'-01', $tenant->timezone)->endOfMonth()->min($now)->toDateString();
            AccountingPeriod::assertOpen($tenant->id, $entryDate);
            $expense = $this->systemAccount($tenant->id, '6010', 'Gaji & upah', 'expense', 'debit', $now);
            $payable = $this->systemAccount($tenant->id, '2020', 'Hutang Gaji', 'liability', 'credit', $now);
            $liabilities = PayrollCalculator::liabilities($id);
            $lines = [[$expense->id, round($total + $advanceTotal + $liabilities['bpjs_employee'] + $liabilities['pph21'], 2), 0]];
            if ($liabilities['bpjs_company'] > 0) {
                $lines[] = [$this->systemAccount($tenant->id, '6011', 'Beban BPJS perusahaan', 'expense', 'debit', $now)->id, $liabilities['bpjs_company'], 0];
            }
            if ($total > 0) {
                $lines[] = [$payable->id, 0, $total];
            }
            foreach (self::REMIT_KINDS as $kind => $account) {
                if ($liabilities[$kind] > 0) {
                    $lines[] = [$this->systemAccount($tenant->id, $account[0], $account[1], 'liability', 'credit', $now)->id, 0, $liabilities[$kind]];
                }
            }
            if ($advanceTotal > 0) {
                $lines[] = [$this->systemAccount($tenant->id, AdvanceLedger::RECEIVABLE_CODE, 'Piutang Karyawan (Kasbon)', 'asset', 'debit', $now)->id, 0, $advanceTotal];
            }
            $entryId = $this->journal($tenant->id, $outlet->id, 'PAY-'.$run->period_key, $entryDate, 'Gaji karyawan '.$run->period_key, 'payroll', $id, 'payroll:'.$id, null, $lines, $now);
            foreach ($items->where('advance_deduction', '>', 0) as $item) {
                AdvanceLedger::allocateFromPayroll($tenant->id, $item->employee_id, (float) $item->advance_deduction, $item->id, $entryDate, $entryId);
            }
            DB::table('payroll_runs')->where('id', $id)->update(['status' => 'posted', 'total_net' => $total, 'posted_at' => $now, 'journal_entry_id' => $entryId, 'updated_at' => $now]);
        });

        return back()->with('success', 'Payroll diposting ke jurnal.');
    }

    /**     * Pembayaran: Dr Hutang Gaji / Cr Kas atau Bank outlet aktif.     */
    public function pay(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['method' => ['required', 'in:cash,bank_transfer']]);
        DB::transaction(function () use ($tenant, $outlet, $id, $data) {
            $run = DB::table('payroll_runs')->where('tenant_id', $tenant->id)->where('id', $id)->lockForUpdate()->first();
            abort_unless($run !== null, 404);
            $this->assertStatus($run, 'posted', 'Payroll harus diposting dan belum dibayar.');
            $cashAccount = DB::table('cash_accounts')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('type', $data['method'] === 'cash' ? 'cash' : 'bank')->where('is_active', true)->first();
            if (! $cashAccount || ! $cashAccount->chart_account_id) {
                throw ValidationException::withMessages(['method' => 'Akun kas atau bank belum disiapkan.']);
            }            $now = now($tenant->timezone);
            $entryDate = $now->toDateString();
            AccountingPeriod::assertOpen($tenant->id, $entryDate);
            $payable = $this->systemAccount($tenant->id, '2020', 'Hutang Gaji', 'liability', 'credit', $now);
            $openShift = $data['method'] === 'cash' ? DB::table('cash_shifts')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('cashier_user_id', auth()->id())->where('status', 'open')->first() : null;
            $total = (float) $run->total_net;
            $entryId = $this->journal($tenant->id, $outlet->id, 'PAYP-'.$run->period_key, $entryDate, 'Pembayaran gaji '.$run->period_key, 'payroll_payment', $id, 'payroll-payment:'.$id, $openShift?->id, [[$payable->id, $total, 0], [$cashAccount->chart_account_id, 0, $total]], $now);
            DB::table('payroll_runs')->where('id', $id)->update(['status' => 'paid', 'paid_at' => $now, 'payment_method' => $data['method'], 'payment_journal_entry_id' => $entryId, 'updated_at' => $now]);
        });

        return back()->with('success', 'Pembayaran gaji dicatat.');
    }

    /**
     * Hitung ulang iuran BPJS dan PPh 21 draft setelah data karyawan atau pengaturan berubah.
     */
    public function recalculate(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $run = $this->findRun($tenant->id, $id);
        $this->assertStatus($run, 'draft', 'Payroll yang sudah diposting tidak bisa dihitung ulang.');
        DB::transaction(fn () => PayrollCalculator::recalculate($tenant, $id));

        return back()->with('success', 'Iuran BPJS dan PPh 21 dihitung ulang.');
    }

    public function settings(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $rates = PayrollRates::all();

        return view('payroll.settings', ['settings' => PayrollCalculator::settings($tenant), 'rates' => $rates, 'jkkOptions' => $rates['bpjs']['jkk_options']]);
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $options = array_map('floatval', PayrollRates::all()['bpjs']['jkk_options']);
        $data = $request->validate(['jkk_rate' => ['required', 'numeric'], 'umk' => ['nullable', 'numeric', 'min:0', 'max:999999999999']]);
        if (! in_array((float) $data['jkk_rate'], $options, true)) {
            throw ValidationException::withMessages(['jkk_rate' => 'Pilih salah satu tarif JKK yang tersedia.']);
        }
        $stored = json_decode((string) $tenant->settings, true) ?: [];
        $stored['payroll'] = ['bpjs_enabled' => $request->boolean('bpjs_enabled'), 'pph21_enabled' => $request->boolean('pph21_enabled'), 'jkk_rate' => (float) $data['jkk_rate'],
            'employer_premium_taxable' => $request->boolean('employer_premium_taxable'), 'umk' => round((float) ($data['umk'] ?? 0), 2)];
        DB::table('tenants')->where('id', $tenant->id)->update(['settings' => json_encode($stored), 'updated_at' => now()]);
        $this->audit($tenant->id, $request, 'payroll.settings_changed', $tenant->id, $stored['payroll']);

        return back()->with('success', 'Pengaturan pajak dan BPJS disimpan. Hitung ulang draft payroll agar angkanya ikut berubah.');
    }

    /**
     * Setoran iuran BPJS dan PPh 21: Dr hutang terkait / Cr Kas atau Bank outlet aktif. Satu kali per jenis per payroll.
     */
    public function remit(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['kind' => ['required', 'in:'.implode(',', array_keys(self::REMIT_KINDS))], 'method' => ['required', 'in:cash,bank_transfer'], 'reference' => ['nullable', 'string', 'max:120']]);
        DB::transaction(function () use ($tenant, $outlet, $id, $data, $request) {
            $run = DB::table('payroll_runs')->where('tenant_id', $tenant->id)->where('id', $id)->lockForUpdate()->first();
            abort_unless($run !== null, 404);
            if (! in_array($run->status, ['posted', 'paid'], true)) {
                throw ValidationException::withMessages(['payroll' => 'Payroll harus diposting sebelum setoran dicatat.']);
            }
            $kind = $data['kind'];
            $amount = PayrollCalculator::liabilities($id)[$kind];
            if ($amount <= 0) {
                throw ValidationException::withMessages(['payroll' => 'Tidak ada kewajiban untuk disetor pada jenis ini.']);
            }
            if (DB::table('payroll_remittances')->where('payroll_run_id', $id)->where('kind', $kind)->exists()) {
                throw ValidationException::withMessages(['payroll' => 'Setoran jenis ini sudah dicatat.']);
            }
            $cashAccount = DB::table('cash_accounts')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('type', $data['method'] === 'cash' ? 'cash' : 'bank')->where('is_active', true)->first();
            if (! $cashAccount || ! $cashAccount->chart_account_id) {
                throw ValidationException::withMessages(['method' => 'Akun kas atau bank belum disiapkan.']);
            }
            $now = now($tenant->timezone);
            $entryDate = $now->toDateString();
            AccountingPeriod::assertOpen($tenant->id, $entryDate);
            [$code, $name] = self::REMIT_KINDS[$kind];
            $payable = $this->systemAccount($tenant->id, $code, $name, 'liability', 'credit', $now);
            $openShift = $data['method'] === 'cash' ? DB::table('cash_shifts')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('cashier_user_id', auth()->id())->where('status', 'open')->first() : null;
            $entryId = $this->journal($tenant->id, $outlet->id, 'REM-'.strtoupper($kind).'-'.$run->period_key, $entryDate, 'Setoran '.$name.' '.$run->period_key, 'payroll_remittance', $id, 'payroll-remit:'.$id.':'.$kind, $openShift?->id, [[$payable->id, $amount, 0], [$cashAccount->chart_account_id, 0, $amount]], $now);
            $rates = PayrollRates::all();
            $dueOn = Carbon::createFromFormat('Y-m-d', $run->period_key.'-01')->addMonthNoOverflow()->day((int) ($rates['due_day'][$kind] ?? 10))->toDateString();
            DB::table('payroll_remittances')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'payroll_run_id' => $id, 'kind' => $kind, 'amount' => $amount, 'due_on' => $dueOn,
                'paid_on' => $entryDate, 'payment_method' => $data['method'], 'reference' => $data['reference'] ?? null, 'journal_entry_id' => $entryId, 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);
            $this->audit($tenant->id, $request, 'payroll.remitted', $id, ['kind' => $kind, 'amount' => $amount]);
        });

        return back()->with('success', 'Setoran dicatat.');
    }

    /**
     * Ekspor rincian per karyawan untuk dilaporkan pemilik atau konsultan pajak (bukan bukti potong resmi).
     */
    public function export(Request $request, string $id): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $tenant = $request->attributes->get('tenant');
        $run = $this->findRun($tenant->id, $id);
        $rows = DB::table('payroll_items')->leftJoin('employees', 'employees.id', '=', 'payroll_items.employee_id')->where('payroll_items.payroll_run_id', $id)->orderBy('payroll_items.employee_name')
            ->get(['payroll_items.*', 'employees.npwp', 'employees.employment_type', 'employees.bpjs_kesehatan_number', 'employees.bpjs_tk_number']);
        $lines = $rows->map(fn ($r) => [$r->employee_name, $r->npwp, $r->ptkp_status, $r->employment_type, $r->bpjs_kesehatan_number, $r->bpjs_tk_number, (float) $r->base_salary + (float) $r->allowance + (float) $r->bonus, (float) $r->taxable_gross,
            (float) $r->bpjs_kes_employee, (float) $r->bpjs_jht_employee, (float) $r->bpjs_jp_employee, (float) $r->bpjs_kes_company, (float) $r->bpjs_jht_company, (float) $r->bpjs_jp_company, (float) $r->bpjs_jkk_company, (float) $r->bpjs_jkm_company,
            $r->pph21_method, $r->pph21_rate, (float) $r->pph21, (float) $r->net_pay]);

        return CsvDownload::stream('payroll-pajak-bpjs-'.$run->period_key.'.csv', ['Nama', 'NPWP', 'PTKP', 'Status kerja', 'No. BPJS Kesehatan', 'No. BPJS TK', 'Penghasilan kotor', 'Bruto kena pajak', 'Kes karyawan', 'JHT karyawan', 'JP karyawan',
            'Kes perusahaan', 'JHT perusahaan', 'JP perusahaan', 'JKK perusahaan', 'JKM perusahaan', 'Metode PPh 21', 'Tarif PPh 21 (%)', 'PPh 21', 'Gaji bersih'], $lines);
    }

    public function slip(Request $request, string $id, string $itemId): View
    {
        $tenant = $request->attributes->get('tenant');
        $run = $this->findRun($tenant->id, $id);
        abort_if($run->status === 'draft', 404);
        $item = DB::table('payroll_items')->where('payroll_run_id', $id)->where('id', $itemId)->first();
        abort_unless($item !== null, 404);

        return view('payroll.slip', compact('run', 'item', 'tenant'));
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function audit(string $tenantId, Request $request, string $action, string $subjectId, array $after): void
    {
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'outlet_id' => $request->attributes->get('outlet')->id ?? null, 'actor_user_id' => auth()->id(), 'action' => $action,
            'subject_type' => 'payroll', 'subject_id' => $subjectId, 'after' => json_encode($after), 'occurred_at' => now()]);
    }

    private function findRun(string $tenantId, string $id): object
    {
        $run = DB::table('payroll_runs')->where('tenant_id', $tenantId)->where('id', $id)->first();
        abort_unless($run !== null, 404);

        return $run;
    }

    private function assertStatus(object $run, string $status, string $message): void
    {
        if ($run->status !== $status) {
            throw ValidationException::withMessages(['payroll' => $message]);
        }
    }

    /**     * @param  array<int, array{0: string, 1: float, 2: float}>  $lines     */
    private function journal(string $tenantId, string $outletId, string $number, string $date, string $description, string $sourceType, string $sourceId, string $key, ?string $shiftId, array $lines, $now): string
    {
        $entryId = (string) Str::uuid();
        DB::table('journal_entries')->insert(['id' => $entryId, 'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'entry_number' => $number, 'entry_date' => $date, 'status' => 'posted', 'description' => $description,            'source_type' => $sourceType, 'source_id' => $sourceId, 'idempotency_key' => $key, 'cash_shift_id' => $shiftId,            'posted_at' => $now, 'posted_by_user_id' => auth()->id(), 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);
        foreach ($lines as [$accountId, $debit, $credit]) {
            DB::table('journal_lines')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'journal_entry_id' => $entryId, 'account_id' => $accountId,                'description' => $description, 'debit' => $debit, 'credit' => $credit, 'created_at' => $now, 'updated_at' => $now]);
        }

        return $entryId;
    }

    private function systemAccount(string $tenantId, string $code, string $name, string $type, string $normal, $now): object
    {
        $account = DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->where('code', $code)->first();
        if ($account) {
            return $account;
        }        DB::table('chart_of_accounts')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'code' => $code, 'name' => $name, 'account_type' => $type,            'normal_balance' => $normal, 'is_system' => true, 'allow_manual_posting' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);

        return DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->where('code', $code)->first();
    }
}
