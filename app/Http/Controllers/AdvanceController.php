<?php

namespace App\Http\Controllers;

use App\Models\AccountingPeriod;
use App\Support\AdvanceLedger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Kasbon karyawan: dicairkan dari kas atau bank (piutang karyawan), dicicil lewat potong gaji atau dilunasi tunai.
 */
class AdvanceController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $status = in_array($request->query('status'), ['active', 'settled', 'cancelled'], true) ? $request->query('status') : null;
        $advances = DB::table('employee_advances')->join('employees', 'employees.id', '=', 'employee_advances.employee_id')
            ->where('employee_advances.tenant_id', $tenant->id)
            ->when($status, fn ($query) => $query->where('employee_advances.status', $status))
            ->orderByDesc('employee_advances.advanced_on')->orderByDesc('employee_advances.created_at')
            ->get(['employee_advances.*', 'employees.name as employee_name']);
        $employees = DB::table('employees')->where('tenant_id', $tenant->id)->where('status', 'active')->orderBy('name')->get(['id', 'name', 'base_salary']);
        $outstanding = round((float) DB::table('employee_advances')->where('tenant_id', $tenant->id)->where('status', 'active')->sum(DB::raw('amount - repaid_total')), 2);

        return view('advances.index', ['advances' => $advances, 'employees' => $employees, 'outstanding' => $outstanding, 'status' => $status, 'today' => now($tenant->timezone)->toDateString()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate([
            'employee_id' => ['required', 'uuid'], 'amount' => ['required', 'numeric', 'gt:0', 'max:99999999999999'],
            'installments' => ['required', 'integer', 'min:1', 'max:60'], 'method' => ['required', 'in:cash,bank_transfer'],
            'advanced_on' => ['required', 'date', 'before_or_equal:today'], 'note' => ['nullable', 'string', 'max:255'],
        ]);
        $employee = DB::table('employees')->where('tenant_id', $tenant->id)->where('id', $data['employee_id'])->where('status', 'active')->first();
        abort_unless($employee !== null, 422, 'Karyawan tidak ditemukan atau tidak aktif.');

        $advanceId = (string) Str::uuid();
        DB::transaction(function () use ($tenant, $outlet, $data, $employee, $advanceId) {
            $now = now($tenant->timezone);
            $amount = round((float) $data['amount'], 2);
            $date = $data['advanced_on'];
            AccountingPeriod::assertOpen($tenant->id, $date);
            $cashAccount = $this->cashAccount($tenant->id, $outlet->id, $data['method']);
            $receivable = $this->receivableAccount($tenant->id, $now);
            $shiftId = $this->openShiftId($tenant->id, $outlet->id, $data['method']);
            $number = $this->nextNumber($tenant->id, $outlet->id, $now);
            $entryId = $this->journal($tenant->id, $outlet->id, 'JV-'.$number, $date, 'Kasbon '.$employee->name.' '.$number, 'employee_advance', $advanceId, 'advance:'.$advanceId.':disburse', $shiftId,
                [[$receivable->id, $amount, 0], [$cashAccount->chart_account_id, 0, $amount]], $now);
            DB::table('employee_advances')->insert([
                'id' => $advanceId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'employee_id' => $employee->id, 'advance_number' => $number, 'advanced_on' => $date,
                'amount' => $amount, 'monthly_installment' => round($amount / (int) $data['installments'], 2), 'repaid_total' => 0, 'method' => $data['method'], 'status' => 'active',
                'note' => $data['note'] ?? null, 'journal_entry_id' => $entryId, 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit($tenant->id, $outlet->id, 'advance.created', $advanceId, ['employee' => $employee->name, 'amount' => $amount, 'installments' => (int) $data['installments']]);
        }, attempts: 3);

        return redirect()->route('advances.show', $advanceId)->with('success', 'Kasbon dicatat dan dijurnal sebagai piutang karyawan.');
    }

    public function show(Request $request, string $id): View
    {
        $tenant = $request->attributes->get('tenant');
        $advance = $this->findAdvance($tenant->id, $id);
        $employee = DB::table('employees')->where('id', $advance->employee_id)->first();
        $repayments = DB::table('employee_advance_repayments')->where('employee_advance_id', $id)->orderBy('paid_on')->orderBy('created_at')->get();
        $payrollPeriods = DB::table('payroll_items')->join('payroll_runs', 'payroll_runs.id', '=', 'payroll_items.payroll_run_id')
            ->whereIn('payroll_items.id', $repayments->pluck('payroll_item_id')->filter()->all())->pluck('payroll_runs.period_key', 'payroll_items.id');

        return view('advances.show', ['advance' => $advance, 'employee' => $employee, 'repayments' => $repayments, 'payrollPeriods' => $payrollPeriods, 'today' => now($tenant->timezone)->toDateString()]);
    }

    public function repay(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['amount' => ['required', 'numeric', 'gt:0', 'max:99999999999999'], 'method' => ['required', 'in:cash,bank_transfer'], 'paid_on' => ['required', 'date', 'before_or_equal:today']]);

        DB::transaction(function () use ($tenant, $outlet, $id, $data) {
            $now = now($tenant->timezone);
            $advance = DB::table('employee_advances')->where('tenant_id', $tenant->id)->where('id', $id)->lockForUpdate()->first();
            abort_unless($advance !== null, 404);
            $balance = round((float) $advance->amount - (float) $advance->repaid_total, 2);
            if ($advance->status !== 'active') {
                throw ValidationException::withMessages(['amount' => 'Kasbon ini sudah tidak aktif.']);
            }
            $amount = round((float) $data['amount'], 2);
            if ($amount > $balance) {
                throw ValidationException::withMessages(['amount' => 'Pelunasan melebihi sisa kasbon (Rp '.number_format($balance, 0, ',', '.').').']);
            }
            AccountingPeriod::assertOpen($tenant->id, $data['paid_on']);
            $cashAccount = $this->cashAccount($tenant->id, $outlet->id, $data['method']);
            $receivable = $this->receivableAccount($tenant->id, $now);
            $shiftId = $this->openShiftId($tenant->id, $outlet->id, $data['method']);
            $key = 'advance:'.$id.':repay:'.Str::uuid();
            $entryId = $this->journal($tenant->id, $outlet->id, 'JV-'.$advance->advance_number.'-R'.(DB::table('employee_advance_repayments')->where('employee_advance_id', $id)->count() + 1), $data['paid_on'],
                'Pelunasan kasbon '.$advance->advance_number, 'employee_advance_repayment', $id, $key, $shiftId, [[$cashAccount->chart_account_id, $amount, 0], [$receivable->id, 0, $amount]], $now);
            AdvanceLedger::allocate($tenant->id, $advance->employee_id, $amount, 'cash', $data['paid_on'], $entryId, null, $id);
            $this->audit($tenant->id, $outlet->id, 'advance.repaid', $id, ['amount' => $amount, 'method' => $data['method']]);
        }, attempts: 3);

        return back()->with('success', 'Pelunasan kasbon dicatat.');
    }

    public function cancel(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        DB::transaction(function () use ($tenant, $outlet, $id, $data) {
            $now = now($tenant->timezone);
            $advance = DB::table('employee_advances')->where('tenant_id', $tenant->id)->where('id', $id)->lockForUpdate()->first();
            abort_unless($advance !== null, 404);
            if ($advance->status !== 'active' || DB::table('employee_advance_repayments')->where('employee_advance_id', $id)->exists()) {
                throw ValidationException::withMessages(['reason' => 'Hanya kasbon aktif yang belum ada pelunasannya yang bisa dibatalkan.']);
            }
            AccountingPeriod::assertOpen($tenant->id, $now->toDateString());
            $original = DB::table('journal_entries')->where('id', $advance->journal_entry_id)->first();
            if ($original && $original->status === 'posted') {
                $reversalId = $this->journal($tenant->id, $outlet->id, 'RV-'.$original->entry_number, $now->toDateString(), 'Pembatalan '.$original->description, 'employee_advance_void', $id, 'advance:'.$id.':reversal', $original->cash_shift_id,
                    DB::table('journal_lines')->where('journal_entry_id', $original->id)->get()->map(fn ($line) => [$line->account_id, (float) $line->credit, (float) $line->debit])->all(), $now);
                DB::table('journal_entries')->where('id', $reversalId)->update(['reversal_of_entry_id' => $original->id]);
                DB::table('journal_entries')->where('id', $original->id)->update(['status' => 'reversed', 'updated_at' => $now]);
            }
            DB::table('employee_advances')->where('id', $id)->update(['status' => 'cancelled', 'updated_at' => $now]);
            $this->audit($tenant->id, $outlet->id, 'advance.cancelled', $id, ['reason' => $data['reason']]);
        }, attempts: 3);

        return back()->with('success', 'Kasbon dibatalkan dan jurnalnya dibalik.');
    }

    private function findAdvance(string $tenantId, string $id): object
    {
        $advance = DB::table('employee_advances')->where('tenant_id', $tenantId)->where('id', $id)->first();
        abort_unless($advance !== null, 404);

        return $advance;
    }

    private function cashAccount(string $tenantId, string $outletId, string $method): object
    {
        $account = DB::table('cash_accounts')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('type', $method === 'cash' ? 'cash' : 'bank')->where('is_active', true)->first();
        if (! $account || ! $account->chart_account_id) {
            throw ValidationException::withMessages(['method' => 'Akun kas atau bank belum disiapkan.']);
        }

        return $account;
    }

    private function openShiftId(string $tenantId, string $outletId, string $method): ?string
    {
        if ($method !== 'cash') {
            return null;
        }

        return DB::table('cash_shifts')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('cashier_user_id', auth()->id())->where('status', 'open')->value('id');
    }

    private function receivableAccount(string $tenantId, $now): object
    {
        $account = DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->where('code', AdvanceLedger::RECEIVABLE_CODE)->first();
        if ($account) {
            return $account;
        }
        DB::table('chart_of_accounts')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'code' => AdvanceLedger::RECEIVABLE_CODE, 'name' => 'Piutang Karyawan (Kasbon)', 'account_type' => 'asset',
            'normal_balance' => 'debit', 'is_system' => true, 'allow_manual_posting' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);

        return DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->where('code', AdvanceLedger::RECEIVABLE_CODE)->first();
    }

    /**
     * @param  array<int, array{0: string, 1: float, 2: float}>  $lines
     */
    private function journal(string $tenantId, string $outletId, string $number, string $date, string $description, string $sourceType, string $sourceId, string $key, ?string $shiftId, array $lines, $now): string
    {
        $entryId = (string) Str::uuid();
        DB::table('journal_entries')->insert(['id' => $entryId, 'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'entry_number' => $number, 'entry_date' => $date, 'status' => 'posted', 'description' => $description,
            'source_type' => $sourceType, 'source_id' => $sourceId, 'idempotency_key' => $key, 'cash_shift_id' => $shiftId, 'posted_at' => $now, 'posted_by_user_id' => auth()->id(), 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);
        foreach ($lines as [$accountId, $debit, $credit]) {
            DB::table('journal_lines')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'journal_entry_id' => $entryId, 'account_id' => $accountId, 'description' => $description, 'debit' => $debit, 'credit' => $credit, 'created_at' => $now, 'updated_at' => $now]);
        }

        return $entryId;
    }

    private function nextNumber(string $tenantId, string $outletId, $now): string
    {
        $scope = ['tenant_id' => $tenantId, 'outlet_id' => $outletId, 'document_type' => 'advance', 'period_key' => $now->format('Y')];
        $counter = DB::table('document_counters')->where($scope)->lockForUpdate()->first();
        if (! $counter) {
            DB::table('document_counters')->insert($scope + ['id' => (string) Str::uuid(), 'prefix' => 'KSB', 'next_number' => 1, 'padding' => 5, 'created_at' => $now, 'updated_at' => $now]);
            $counter = DB::table('document_counters')->where($scope)->lockForUpdate()->first();
        }
        DB::table('document_counters')->where('id', $counter->id)->update(['next_number' => $counter->next_number + 1, 'updated_at' => $now]);

        return $counter->prefix.'/'.$scope['period_key'].'/'.str_pad((string) $counter->next_number, $counter->padding, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function audit(string $tenantId, string $outletId, string $action, string $subjectId, array $after): void
    {
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'actor_user_id' => auth()->id(), 'action' => $action,
            'subject_type' => 'employee_advance', 'subject_id' => $subjectId, 'after' => json_encode($after), 'ip_address' => request()->ip(), 'occurred_at' => now()]);
    }
}
