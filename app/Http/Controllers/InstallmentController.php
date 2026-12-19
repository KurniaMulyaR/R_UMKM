<?php

namespace App\Http\Controllers;

use App\Models\AccountingPeriod;
use App\Services\Terbilang;
use App\Support\InboxSettings;
use App\Support\InstallmentMath;
use App\Support\WhatsAppReminder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

/**
 * Cicilan syariah (akad murabahah): margin tetap dikunci di akad, tanpa bunga berjalan.
 *
 * Pembukuan: barang dijual kredit lewat kasir (piutang 1200, penjualan, HPP), lalu margin dicatat sebagai
 * piutang tambahan dengan lawan margin ditangguhkan (2160). Tiap cicilan masuk mengurangi piutang dan
 * mengakui bagian margin periode itu sebagai pendapatan margin (4040). Denda (opsional) masuk dana sosial (2170).
 * Perlakuan akuntansi ini perlu direview akuntan syariah sebelum dipakai luas.
 */
class InstallmentController extends Controller
{
    private const STATUS_LABELS = ['pending' => 'Pengajuan', 'approved' => 'Disetujui', 'active' => 'Berjalan', 'completed' => 'Lunas', 'rejected' => 'Ditolak / batal'];

    private const METHODS = ['cash' => 'Tunai', 'bank_transfer' => 'Transfer', 'qris_external' => 'QRIS'];

    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $status = (string) $request->query('status', '');
        $today = now($tenant->timezone)->toDateString();
        $contracts = DB::table('installment_contracts')->join('customers', 'customers.id', '=', 'installment_contracts.customer_id')
            ->where('installment_contracts.tenant_id', $tenant->id)->where('installment_contracts.outlet_id', $outlet->id)
            ->when($status !== '', fn ($query) => $query->where('installment_contracts.status', $status))
            ->orderByDesc('installment_contracts.created_at')->limit(200)->get(['installment_contracts.*', 'customers.name as customer_name']);
        $overdue = DB::table('installment_schedules')->where('tenant_id', $tenant->id)->where('status', 'pending')->where('due_date', '<', $today)
            ->whereIn('contract_id', $contracts->pluck('id'))->get(['contract_id', 'due_date'])->groupBy('contract_id');
        $contracts = $contracts->map(function ($contract) use ($overdue, $today) {
            $late = $overdue[$contract->id] ?? collect();
            $oldest = $late->min('due_date');
            $contract->health = $contract->status !== 'active' ? null : ($late->isEmpty() ? 'Lancar' : (($late->count() >= 3 || Carbon::parse($oldest)->diffInDays($today) > 30) ? 'Bermasalah' : 'Terlambat'));

            return $contract;
        });

        return view('installments.index', ['contracts' => $contracts, 'status' => $status, 'labels' => self::STATUS_LABELS, 'configured' => InstallmentMath::settings($tenant)['schemes'] !== []]);
    }

    public function settings(Request $request): View
    {
        return view('installments.settings', ['settings' => InstallmentMath::settings($request->attributes->get('tenant'))]);
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate([
            'schemes' => ['nullable', 'array', 'max:20'], 'schemes.*.months' => ['nullable', 'integer', 'min:6', 'max:60'], 'schemes.*.margin' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'min_dp_percent' => ['nullable', 'numeric', 'min:0', 'max:90'], 'fine_enabled' => ['nullable', 'boolean'], 'fine_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'early_discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'], 'show_in_catalog' => ['nullable', 'boolean'],
        ]);
        $schemes = [];
        foreach ($data['schemes'] ?? [] as $row) {
            if (($row['months'] ?? '') !== '' && ($row['margin'] ?? '') !== '') {
                $schemes[(int) $row['months']] = (float) $row['margin'];
            }
        }
        if ($schemes === []) {
            throw ValidationException::withMessages(['schemes' => 'Isi minimal satu tenor beserta margin per tahunnya.']);
        }
        ksort($schemes);
        $settings = json_decode((string) $tenant->settings, true) ?: [];
        $settings['installment'] = ['schemes' => $schemes, 'min_dp_percent' => (float) ($data['min_dp_percent'] ?? 0), 'fine_enabled' => $request->boolean('fine_enabled'),
            'fine_amount' => (float) ($data['fine_amount'] ?? 0), 'early_discount_percent' => (float) ($data['early_discount_percent'] ?? 0), 'show_in_catalog' => $request->boolean('show_in_catalog')];
        DB::table('tenants')->where('id', $tenant->id)->update(['settings' => json_encode($settings), 'updated_at' => now()]);
        $this->audit($tenant->id, $request->attributes->get('outlet')->id, 'installment.settings_updated', $tenant->id, ['tenors' => array_keys($schemes), 'fine_enabled' => $request->boolean('fine_enabled')], now($tenant->timezone));

        return back()->with('success', 'Pengaturan cicilan disimpan. Akad yang sudah dibuat tidak berubah.');
    }

    public function simulate(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $settings = InstallmentMath::settings($tenant);
        $price = max(0.0, (float) $request->query('price', 0));
        $dp = max(0.0, (float) $request->query('down_payment', 0));
        $rows = [];
        if ($price > 0 && $dp < $price) {
            $financed = $price - $dp;
            foreach ($settings['schemes'] as $months => $rate) {
                $margin = InstallmentMath::margin($financed, $rate, $months);
                $rows[] = ['months' => $months, 'rate' => $rate, 'margin' => $margin, 'total' => round($financed + $margin, 2), 'monthly' => round(($financed + $margin) / $months, 2)];
            }
        }

        return view('installments.simulate', ['rows' => $rows, 'price' => $price, 'dp' => $dp, 'settings' => $settings]);
    }

    public function create(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $settings = InstallmentMath::settings($tenant);
        $customers = DB::table('customers')->where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('name')->get(['id', 'name']);

        return view('installments.form', ['customers' => $customers, 'catalog' => app(QuotationController::class)->catalogFor($tenant->id, $outlet->id), 'settings' => $settings, 'firstDue' => now($tenant->timezone)->addMonth()->format('Y-m-d')]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $settings = InstallmentMath::settings($tenant);
        $data = $request->validate([
            'customer_id' => ['required', 'uuid'], 'occupation' => ['nullable', 'string', 'max:160'], 'income_note' => ['nullable', 'string', 'max:160'], 'guarantor' => ['nullable', 'string', 'max:255'], 'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:30'], 'lines.*.variant_id' => ['required', 'uuid'], 'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'], 'lines.*.unit_price' => ['required', 'numeric', 'min:0', 'max:99999999999'],
            'down_payment' => ['nullable', 'numeric', 'min:0', 'max:99999999999'], 'tenor_months' => ['required', 'integer'], 'first_due_date' => ['required', 'date', 'after:today'],
        ]);
        if (! isset($settings['schemes'][(int) $data['tenor_months']])) {
            throw ValidationException::withMessages(['tenor_months' => 'Tenor ini belum diatur di pengaturan cicilan.']);
        }
        abort_unless(DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $data['customer_id'])->where('is_active', true)->exists(), 404);
        $variants = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->where('product_variants.tenant_id', $tenant->id)
            ->whereIn('product_variants.id', collect($data['lines'])->pluck('variant_id'))->get(['product_variants.id', 'products.name', 'product_variants.name as variant_name'])->keyBy('id');
        $cashPrice = 0.0;
        foreach ($data['lines'] as $line) {
            abort_unless($variants->has($line['variant_id']), 404);
            $cashPrice += round((float) $line['quantity'] * (float) $line['unit_price'], 2);
        }
        $cashPrice = round($cashPrice, 2);
        $dp = round((float) ($data['down_payment'] ?? 0), 2);
        if ($dp >= $cashPrice) {
            throw ValidationException::withMessages(['down_payment' => 'Uang muka harus lebih kecil dari harga barang.']);
        }
        if ($cashPrice > 0 && $dp < round($cashPrice * $settings['min_dp_percent'] / 100, 2)) {
            throw ValidationException::withMessages(['down_payment' => 'Uang muka minimum '.rtrim(rtrim(number_format($settings['min_dp_percent'], 2, ',', '.'), '0'), ',').'% dari harga barang.']);
        }
        $months = (int) $data['tenor_months'];
        $rate = $settings['schemes'][$months];
        $financed = round($cashPrice - $dp, 2);
        $margin = InstallmentMath::margin($financed, $rate, $months);

        $id = DB::transaction(function () use ($tenant, $outlet, $data, $variants, $cashPrice, $dp, $financed, $margin, $months, $rate) {
            $now = now($tenant->timezone);
            $id = (string) Str::uuid();
            DB::table('installment_contracts')->insert([
                'id' => $id, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'contract_number' => $this->nextNumber($tenant->id, $outlet->id, $now), 'status' => 'pending', 'customer_id' => $data['customer_id'],
                'occupation' => $data['occupation'] ?? null, 'income_note' => $data['income_note'] ?? null, 'guarantor' => $data['guarantor'] ?? null, 'notes' => $data['notes'] ?? null,
                'cash_price' => $cashPrice, 'down_payment' => $dp, 'financed_amount' => $financed, 'tenor_months' => $months, 'margin_rate_year' => $rate, 'margin_total' => $margin, 'total_payable' => round($financed + $margin, 2),
                'first_due_date' => $data['first_due_date'], 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($data['lines'] as $line) {
                $variant = $variants[$line['variant_id']];
                DB::table('installment_contract_items')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'contract_id' => $id, 'product_variant_id' => $line['variant_id'],
                    'name_snapshot' => $variant->name.($variant->variant_name !== 'Default' ? ' — '.$variant->variant_name : ''), 'quantity' => $line['quantity'], 'unit_price' => $line['unit_price'],
                    'line_total' => round((float) $line['quantity'] * (float) $line['unit_price'], 2), 'created_at' => $now, 'updated_at' => $now]);
            }
            $this->insertSchedule($tenant->id, $id, InstallmentMath::schedule($financed, $margin, $months, Carbon::parse($data['first_due_date'], $tenant->timezone)), $now);
            $this->audit($tenant->id, $outlet->id, 'installment.created', $id, ['cash_price' => $cashPrice, 'tenor' => $months, 'margin' => $margin], $now);

            return $id;
        });

        return redirect()->route('installments.show', $id)->with('success', 'Pengajuan cicilan disimpan. Menunggu persetujuan.');
    }

    public function show(Request $request, string $id): View
    {
        $tenant = $request->attributes->get('tenant');
        $contract = $this->findOrFail($request, $id);
        $settings = InstallmentMath::settings($tenant);
        $today = now($tenant->timezone)->toDateString();
        $schedules = DB::table('installment_schedules')->where('tenant_id', $tenant->id)->where('contract_id', $id)->where('status', '!=', 'replaced')->orderBy('sequence')->get();
        $pending = $schedules->where('status', 'pending');
        $remainingMargin = round((float) $pending->sum('margin_amount') - (float) $pending->sum('paid_margin'), 2);

        return view('installments.show', [
            'contract' => $contract, 'customer' => DB::table('customers')->where('id', $contract->customer_id)->first(), 'items' => DB::table('installment_contract_items')->where('contract_id', $id)->orderBy('created_at')->get(),
            'schedules' => $schedules, 'payments' => DB::table('installment_payments')->where('contract_id', $id)->orderBy('received_at')->get(), 'labels' => self::STATUS_LABELS, 'methods' => self::METHODS, 'settings' => $settings, 'today' => $today,
            'remainingPrincipal' => round((float) $pending->sum('principal_amount') - (float) $pending->sum('paid_principal'), 2),
            'communications' => DB::table('installment_communications')->leftJoin('users', 'users.id', '=', 'installment_communications.user_id')->where('installment_communications.contract_id', $id)->orderByDesc('installment_communications.occurred_at')->limit(50)->get(['installment_communications.*', 'users.name as user_name']), 'remainingMargin' => $remainingMargin,
            'whatsappReady' => InboxSettings::isReady(InboxSettings::find($tenant->id)), 'earlyDiscount' => round($remainingMargin * $settings['early_discount_percent'] / 100, 2), 'sale' => $contract->sale_id ? DB::table('sales')->where('id', $contract->sale_id)->first() : null,
        ]);
    }

    public function approve(Request $request, string $id): RedirectResponse
    {
        return $this->transition($request, $id, 'pending', 'approved', 'installment.approved', 'Akad disetujui. Siap diserahkan.');
    }

    public function reject(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        DB::transaction(function () use ($tenant, $outlet, $id, $data) {
            $contract = $this->lockContract($tenant->id, $outlet->id, $id);
            abort_unless(in_array($contract->status, ['pending', 'approved'], true), 422, 'Hanya pengajuan yang belum diserahkan yang bisa ditolak atau dibatalkan.');
            $now = now($tenant->timezone);
            DB::table('installment_contracts')->where('id', $id)->update(['status' => 'rejected', 'reject_reason' => $data['reason'], 'updated_at' => $now]);
            $this->audit($tenant->id, $outlet->id, 'installment.rejected', $id, ['reason' => $data['reason']], $now);
        });

        return redirect()->route('installments.show', $id)->with('success', 'Pengajuan ditutup.');
    }

    public function activate(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['method' => ['required', 'in:cash,bank_transfer,qris_external']]);

        DB::transaction(function () use ($tenant, $outlet, $id, $data) {
            $contract = $this->lockContract($tenant->id, $outlet->id, $id);
            abort_unless($contract->status === 'approved', 422, 'Hanya akad yang sudah disetujui yang bisa diserahkan.');
            $now = now($tenant->timezone);
            $items = DB::table('installment_contract_items')->where('contract_id', $id)->orderBy('created_at')->get();
            $checkout = [
                'client_transaction_id' => $contract->id, 'customer_id' => $contract->customer_id, 'discount' => 0, 'discount_approved_by' => auth()->id(), 'cash_received' => 0,
                'notes' => 'Cicilan syariah '.$contract->contract_number,
                'items' => $items->map(fn ($item) => ['variant_id' => $item->product_variant_id, 'unit_id' => null, 'quantity' => (float) $item->quantity, 'unit_price' => (float) $item->unit_price, 'serials' => []])->all(),
                'payments' => [['method' => 'credit', 'amount' => 1]], 'payments_follow_total' => true,
            ];
            $saleId = app(PosController::class)->processCheckout($tenant, $outlet, $checkout, 0.0, null, true);
            $sale = DB::table('sales')->where('id', $saleId)->first();
            if (abs((float) $sale->grand_total - (float) $contract->cash_price) > 0.01) {
                throw ValidationException::withMessages(['cash_price' => 'Total penjualan ('.number_format((float) $sale->grand_total, 0, ',', '.').') berbeda dari harga akad. Promo, loyalitas, atau PPN aktif mengubah total; sesuaikan dulu lalu buat akad baru.']);
            }
            AccountingPeriod::assertOpen($tenant->id, $now);
            DB::table('installment_contracts')->where('id', $id)->update(['status' => 'active', 'sale_id' => $saleId, 'activated_at' => $now, 'updated_at' => $now]);
            $contract->sale_id = $saleId;
            $margin = (float) $contract->margin_total;
            if ($margin > 0) {
                $this->post($tenant, $outlet, $contract, 'margin', 'Margin murabahah '.$contract->contract_number, [
                    [$this->account($tenant->id, '1200', 'Piutang Pelanggan', 'asset', 'debit', $now), $margin, 0, $contract->customer_id],
                    [$this->account($tenant->id, '2160', 'Margin Murabahah Ditangguhkan', 'liability', 'credit', $now), 0, $margin, null],
                ], $now);
            }
            if ((float) $contract->down_payment > 0) {
                $this->receive($tenant, $outlet, $contract, $data['method'], 'down_payment', null, (float) $contract->down_payment, (float) $contract->down_payment, 0.0, 0.0, 0.0, (float) $contract->down_payment, 0.0, $now);
            }
            $this->audit($tenant->id, $outlet->id, 'installment.activated', $id, ['sale_id' => $saleId], $now);
        });

        return redirect()->route('installments.show', $id)->with('success', 'Barang diserahkan, margin dikunci, dan uang muka dicatat.');
    }

    public function pay(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['method' => ['required', 'in:cash,bank_transfer,qris_external'], 'charge_fine' => ['nullable', 'boolean'], 'amount' => ['nullable', 'numeric', 'gt:0', 'max:99999999999']]);

        DB::transaction(function () use ($tenant, $outlet, $id, $data, $request) {
            $contract = $this->lockContract($tenant->id, $outlet->id, $id);
            abort_unless($contract->status === 'active', 422, 'Hanya akad berjalan yang menerima cicilan.');
            $now = now($tenant->timezone);
            $schedule = DB::table('installment_schedules')->where('contract_id', $id)->where('status', 'pending')->orderBy('sequence')->lockForUpdate()->first();
            abort_unless($schedule !== null, 422, 'Tidak ada cicilan tersisa.');
            $remaining = round((float) $schedule->amount - (float) $schedule->paid_amount, 2);
            $amount = isset($data['amount']) ? round((float) $data['amount'], 2) : $remaining;
            if ($amount > $remaining + 0.004) {
                throw ValidationException::withMessages(['amount' => 'Nominal melebihi sisa cicilan ini ('.number_format($remaining, 0, ',', '.').').']);
            }
            $fine = 0.0;
            if ($request->boolean('charge_fine')) {
                $settings = InstallmentMath::settings($tenant);
                if (! $settings['fine_enabled'] || $settings['fine_amount'] <= 0) {
                    throw ValidationException::withMessages(['charge_fine' => 'Denda belum diaktifkan di pengaturan cicilan.']);
                }
                if ($schedule->late_reason !== 'able' || Carbon::parse($schedule->due_date)->gte($now->toDateString())) {
                    throw ValidationException::withMessages(['charge_fine' => 'Denda hanya untuk cicilan yang lewat jatuh tempo dan ditandai "mampu tetapi menunda".']);
                }
                if ((float) $schedule->fine_paid > 0) {
                    throw ValidationException::withMessages(['charge_fine' => 'Denda untuk cicilan ini sudah pernah dikenakan.']);
                }
                $fine = $settings['fine_amount'];
            }
            $remainingMargin = round((float) $schedule->margin_amount - (float) $schedule->paid_margin, 2);
            $complete = $amount >= $remaining - 0.004;
            $marginPart = $complete ? $remainingMargin : min($remainingMargin, round($amount * (float) $schedule->margin_amount / (float) $schedule->amount, 2));
            $principalPart = round($amount - $marginPart, 2);
            $this->receive($tenant, $outlet, $contract, $data['method'], 'installment', $schedule->id, $amount, $amount, $marginPart, $marginPart, $fine, $principalPart, 0.0, $now);
            DB::table('installment_schedules')->where('id', $schedule->id)->update([
                'paid_amount' => round((float) $schedule->paid_amount + $amount, 2), 'paid_principal' => round((float) $schedule->paid_principal + $principalPart, 2),
                'paid_margin' => round((float) $schedule->paid_margin + $marginPart, 2), 'fine_paid' => round((float) $schedule->fine_paid + $fine, 2),
                'status' => $complete ? 'paid' : 'pending', 'paid_at' => $complete ? $now : null, 'updated_at' => $now,
            ]);
            $this->completeIfDone($contract->id, $now);
        });

        return redirect()->route('installments.show', $id)->with('success', 'Pembayaran diterima dan kwitansi dibuat.');
    }

    public function logCommunication(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['channel' => ['required', 'in:whatsapp,phone,visit,other'], 'note' => ['required', 'string', 'min:2', 'max:500'], 'schedule_id' => ['nullable', 'uuid']]);
        $this->findOrFail($request, $id);
        $this->insertCommunication($tenant, $id, $data['schedule_id'] ?? null, $data['channel'], $data['note']);

        return redirect()->route('installments.show', $id)->with('success', 'Riwayat komunikasi dicatat.');
    }

    /**
     * Pengingat lewat WhatsApp: membuka wa.me dengan pesan siap kirim dan mencatatnya di riwayat. Bukan pengiriman otomatis.
     */
    public function remind(Request $request, string $id, string $scheduleId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $contract = $this->findOrFail($request, $id);
        $schedule = DB::table('installment_schedules')->where('tenant_id', $tenant->id)->where('contract_id', $id)->where('id', $scheduleId)->where('status', 'pending')->first();
        abort_unless($schedule !== null, 404);
        $customer = DB::table('customers')->where('id', $contract->customer_id)->first();
        $phone = preg_replace('/\D+/', '', (string) $customer->phone);
        if ($phone === '') {
            throw ValidationException::withMessages(['phone' => 'Pelanggan belum punya nomor telepon.']);
        }
        $phone = str_starts_with($phone, '0') ? '62'.substr($phone, 1) : $phone;
        $remaining = round((float) $schedule->amount - (float) $schedule->paid_amount, 2);
        $late = $schedule->due_date < now($tenant->timezone)->toDateString();
        $text = 'Assalamualaikum '.$customer->name.', pengingat cicilan '.$contract->contract_number.' ke-'.$schedule->sequence.' sebesar Rp '.number_format($remaining, 0, ',', '.')
            .($late ? ' yang jatuh tempo '.Carbon::parse($schedule->due_date)->format('d/m/Y').'.' : ' jatuh tempo '.Carbon::parse($schedule->due_date)->format('d/m/Y').'.')
            .' Jika ada kendala pembayaran, silakan hubungi kami untuk dibantu. Terima kasih. - '.$tenant->name;
        $this->insertCommunication($tenant, $id, $scheduleId, 'whatsapp', 'Pengingat cicilan ke-'.$schedule->sequence.' dibuka via WhatsApp');

        return redirect()->away('https://wa.me/'.$phone.'?text='.rawurlencode($text));
    }

    /** Sends the reminder through the official WhatsApp API (approved template) and logs it in history and inbox. */
    public function remindWhatsapp(Request $request, string $id, string $scheduleId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $contract = $this->findOrFail($request, $id);
        $schedule = DB::table('installment_schedules')->where('tenant_id', $tenant->id)->where('contract_id', $id)->where('id', $scheduleId)->where('status', 'pending')->first();
        abort_unless($schedule !== null, 404);
        $customer = DB::table('customers')->where('id', $contract->customer_id)->first();
        $setting = InboxSettings::find($tenant->id);
        try {
            if ($setting === null) {
                throw new RuntimeException('WhatsApp resmi belum diatur di Pengaturan WhatsApp.');
            }
            WhatsAppReminder::send($setting, $tenant->id, $customer->id, $customer->name, (string) $customer->phone, $setting->reminder_installment_template,
                WhatsAppReminder::installmentParams($tenant, $customer, $contract, $schedule, now($tenant->timezone)->startOfDay()), $request->user()->id);
        } catch (RuntimeException $exception) {
            return redirect()->route('installments.show', $id)->withErrors(['phone' => $exception->getMessage()]);
        }
        $this->insertCommunication($tenant, $id, $scheduleId, 'whatsapp', 'Pengingat cicilan ke-'.$schedule->sequence.' terkirim lewat WhatsApp resmi');

        return redirect()->route('installments.show', $id)->with('success', 'Pengingat terkirim ke '.$customer->name.' lewat WhatsApp.');
    }

    public function markLate(Request $request, string $id, string $scheduleId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['late_reason' => ['required', 'in:able,unable'], 'late_note' => ['nullable', 'string', 'max:255']]);
        $this->findOrFail($request, $id);
        $updated = DB::table('installment_schedules')->where('tenant_id', $tenant->id)->where('contract_id', $id)->where('id', $scheduleId)->where('status', 'pending')
            ->update(['late_reason' => $data['late_reason'], 'late_note' => $data['late_note'] ?? null, 'updated_at' => now($tenant->timezone)]);
        abort_unless($updated === 1, 404);
        $this->audit($tenant->id, $outlet->id, 'installment.late_marked', $id, ['schedule' => $scheduleId, 'reason' => $data['late_reason']], now($tenant->timezone));

        return redirect()->route('installments.show', $id)->with('success', 'Alasan keterlambatan dicatat.');
    }

    public function restructure(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['new_months' => ['required', 'integer', 'min:1', 'max:60'], 'first_due_date' => ['required', 'date', 'after:today']]);

        DB::transaction(function () use ($tenant, $outlet, $id, $data) {
            $contract = $this->lockContract($tenant->id, $outlet->id, $id);
            abort_unless($contract->status === 'active', 422, 'Hanya akad berjalan yang bisa dijadwalkan ulang.');
            $now = now($tenant->timezone);
            $pending = DB::table('installment_schedules')->where('contract_id', $id)->where('status', 'pending')->lockForUpdate()->get();
            abort_if($pending->isEmpty(), 422, 'Tidak ada cicilan tersisa.');
            $principal = round((float) $pending->sum('principal_amount') - (float) $pending->sum('paid_principal'), 2);
            $margin = round((float) $pending->sum('margin_amount') - (float) $pending->sum('paid_margin'), 2);
            $next = (int) DB::table('installment_schedules')->where('contract_id', $id)->max('sequence') + 1;
            DB::table('installment_schedules')->whereIn('id', $pending->pluck('id'))->update(['status' => 'replaced', 'updated_at' => $now]);
            $this->insertSchedule($tenant->id, $id, InstallmentMath::schedule($principal, $margin, (int) $data['new_months'], Carbon::parse($data['first_due_date'], $tenant->timezone), $next), $now);
            DB::table('installment_contracts')->where('id', $id)->update(['restructure_count' => $contract->restructure_count + 1, 'updated_at' => $now]);
            $this->audit($tenant->id, $outlet->id, 'installment.restructured', $id, ['principal' => $principal, 'margin' => $margin, 'months' => (int) $data['new_months']], $now);
        });

        return redirect()->route('installments.show', $id)->with('success', 'Sisa cicilan dijadwalkan ulang tanpa margin atau denda tambahan.');
    }

    public function settle(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['method' => ['required', 'in:cash,bank_transfer,qris_external']]);

        DB::transaction(function () use ($tenant, $outlet, $id, $data) {
            $contract = $this->lockContract($tenant->id, $outlet->id, $id);
            abort_unless($contract->status === 'active', 422, 'Hanya akad berjalan yang bisa dilunasi.');
            $now = now($tenant->timezone);
            $pending = DB::table('installment_schedules')->where('contract_id', $id)->where('status', 'pending')->lockForUpdate()->get();
            abort_if($pending->isEmpty(), 422, 'Tidak ada cicilan tersisa.');
            $principal = round((float) $pending->sum('principal_amount') - (float) $pending->sum('paid_principal'), 2);
            $margin = round((float) $pending->sum('margin_amount') - (float) $pending->sum('paid_margin'), 2);
            $discount = round($margin * InstallmentMath::settings($tenant)['early_discount_percent'] / 100, 2);
            $cash = round($principal + $margin - $discount, 2);
            $this->receive($tenant, $outlet, $contract, $data['method'], 'settlement', null, $cash, round($principal + $margin, 2), $margin, round($margin - $discount, 2), 0.0, $principal, $discount, $now);
            DB::table('installment_schedules')->whereIn('id', $pending->pluck('id'))->update(['status' => 'paid', 'paid_at' => $now, 'paid_amount' => DB::raw('amount'), 'paid_principal' => DB::raw('principal_amount'), 'paid_margin' => DB::raw('margin_amount'), 'updated_at' => $now]);
            $this->completeIfDone($id, $now);
        });

        return redirect()->route('installments.show', $id)->with('success', 'Akad dilunasi lebih awal.');
    }

    public function printContract(Request $request, string $id): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $contract = $this->findOrFail($request, $id);
        abort_if($contract->status === 'rejected', 422, 'Akad yang ditolak tidak bisa dicetak.');

        return view('documents.installment-contract', [
            'tenant' => $tenant, 'outlet' => $outlet, 'contract' => $contract, 'number' => $contract->contract_number, 'customer' => DB::table('customers')->where('id', $contract->customer_id)->first(),
            'items' => DB::table('installment_contract_items')->where('contract_id', $id)->orderBy('created_at')->get(), 'settings' => InstallmentMath::settings($tenant),
            'schedules' => DB::table('installment_schedules')->where('contract_id', $id)->where('status', '!=', 'replaced')->orderBy('sequence')->get(), 'backUrl' => route('installments.show', $id),
        ]);
    }

    public function printReceipt(Request $request, string $id, string $paymentId): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $contract = $this->findOrFail($request, $id);
        $payment = DB::table('installment_payments')->where('tenant_id', $tenant->id)->where('contract_id', $id)->where('id', $paymentId)->first();
        abort_unless($payment !== null, 404);

        return view('documents.installment-receipt', [
            'tenant' => $tenant, 'outlet' => $outlet, 'contract' => $contract, 'payment' => $payment, 'number' => $payment->receipt_number, 'customer' => DB::table('customers')->where('id', $contract->customer_id)->first(),
            'schedule' => $payment->schedule_id ? DB::table('installment_schedules')->where('id', $payment->schedule_id)->first() : null, 'words' => Terbilang::rupiah((float) $payment->amount + (float) $payment->fine_amount),
            'methods' => self::METHODS, 'backUrl' => route('installments.show', $id),
        ]);
    }

    private function transition(Request $request, string $id, string $from, string $to, string $action, string $message): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        DB::transaction(function () use ($tenant, $outlet, $id, $from, $to, $action) {
            $contract = $this->lockContract($tenant->id, $outlet->id, $id);
            abort_unless($contract->status === $from, 422, 'Status akad tidak sesuai.');
            $now = now($tenant->timezone);
            DB::table('installment_contracts')->where('id', $id)->update(['status' => $to, 'approved_by_user_id' => auth()->id(), 'approved_at' => $now, 'updated_at' => $now]);
            $this->audit($tenant->id, $outlet->id, $action, $id, [], $now);
        });

        return redirect()->route('installments.show', $id)->with('success', $message);
    }

    /**
     * Satu penerimaan uang: payments + alokasi ke penjualan + jurnal + kwitansi.
     *
     * @param  float  $cash  uang yang diterima (tanpa denda)
     * @param  float  $receivable  piutang yang dikurangi
     * @param  float  $deferredMargin  margin ditangguhkan yang dilepas
     * @param  float  $marginRevenue  margin yang diakui sebagai pendapatan
     * @param  float  $principalPart  porsi pokok yang dialokasikan ke penjualan
     */
    private function receive(object $tenant, object $outlet, object $contract, string $method, string $kind, ?string $scheduleId, float $cash, float $receivable, float $deferredMargin, float $marginRevenue, float $fine, float $principalPart, float $marginDiscount, $now): void
    {
        $shift = DB::table('cash_shifts')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('cashier_user_id', auth()->id())->where('status', 'open')->lockForUpdate()->first();
        if (! $shift) {
            throw ValidationException::withMessages(['shift' => 'Buka shift kasir dulu untuk menerima pembayaran.']);
        }
        $accountType = ['cash' => 'cash', 'bank_transfer' => 'bank', 'qris_external' => 'qris_clearing'][$method];
        $cashAccount = DB::table('cash_accounts')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('type', $accountType)->where('is_active', true)->first();
        if (! $cashAccount) {
            throw ValidationException::withMessages(['method' => 'Akun metode pembayaran belum disiapkan.']);
        }
        AccountingPeriod::assertOpen($tenant->id, $now);
        $sequence = DB::table('installment_payments')->where('contract_id', $contract->id)->count() + 1;
        $receiptNumber = 'KWT-'.$contract->contract_number.'-'.str_pad((string) $sequence, 2, '0', STR_PAD_LEFT);
        $total = round($cash + $fine, 2);
        $paymentId = (string) Str::uuid();
        DB::table('payments')->insert([
            'id' => $paymentId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'cash_shift_id' => $shift->id, 'customer_id' => $contract->customer_id, 'cash_account_id' => $cashAccount->id, 'confirmed_by_user_id' => auth()->id(),
            'payment_number' => 'PAY-'.$receiptNumber, 'method' => $method, 'status' => 'confirmed', 'amount' => $total, 'received_at' => $now, 'confirmed_at' => $now, 'idempotency_key' => 'installment:'.$contract->id.':'.$sequence,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        if ($principalPart > 0) {
            DB::table('payment_allocations')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'payment_id' => $paymentId, 'sale_id' => $contract->sale_id, 'amount' => round($principalPart, 2), 'created_at' => $now, 'updated_at' => $now]);
            DB::table('sales')->where('id', $contract->sale_id)->increment('paid_total', round($principalPart, 2));
        }
        $lines = [[$cashAccount->chart_account_id, $total, 0, null], [$this->account($tenant->id, '1200', 'Piutang Pelanggan', 'asset', 'debit', $now), 0, $receivable, $contract->customer_id]];
        if ($deferredMargin > 0) {
            $lines[] = [$this->account($tenant->id, '2160', 'Margin Murabahah Ditangguhkan', 'liability', 'credit', $now), $deferredMargin, 0, null];
        }
        if ($marginRevenue > 0) {
            $lines[] = [$this->account($tenant->id, '4040', 'Pendapatan Margin Murabahah', 'revenue', 'credit', $now), 0, $marginRevenue, null];
        }
        if ($fine > 0) {
            $lines[] = [$this->account($tenant->id, '2170', 'Dana Sosial (Denda Cicilan)', 'liability', 'credit', $now), 0, $fine, null];
        }
        $this->post($tenant, $outlet, $contract, 'pay'.$sequence, 'Penerimaan '.$receiptNumber, $lines, $now);
        DB::table('installment_payments')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'contract_id' => $contract->id, 'schedule_id' => $scheduleId, 'payment_id' => $paymentId, 'kind' => $kind,
            'receipt_number' => $receiptNumber, 'amount' => $cash, 'fine_amount' => $fine, 'margin_discount' => $marginDiscount, 'method' => $method, 'received_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $this->audit($tenant->id, $outlet->id, 'installment.payment_received', $contract->id, ['receipt' => $receiptNumber, 'kind' => $kind, 'amount' => $cash, 'fine' => $fine], $now);
    }

    private function insertCommunication(object $tenant, string $contractId, ?string $scheduleId, string $channel, string $note): void
    {
        $now = now($tenant->timezone);
        DB::table('installment_communications')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'contract_id' => $contractId, 'schedule_id' => $scheduleId, 'user_id' => auth()->id(),
            'channel' => $channel, 'note' => $note, 'occurred_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    }

    private function completeIfDone(string $contractId, $now): void
    {
        if (! DB::table('installment_schedules')->where('contract_id', $contractId)->where('status', 'pending')->exists()) {
            DB::table('installment_contracts')->where('id', $contractId)->update(['status' => 'completed', 'completed_at' => $now, 'updated_at' => $now]);
        }
    }

    /**
     * @param  list<array{sequence: int, due_date: string, principal: float, margin: float, amount: float}>  $rows
     */
    private function insertSchedule(string $tenantId, string $contractId, array $rows, $now): void
    {
        foreach ($rows as $row) {
            DB::table('installment_schedules')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'contract_id' => $contractId, 'sequence' => $row['sequence'], 'due_date' => $row['due_date'],
                'principal_amount' => $row['principal'], 'margin_amount' => $row['margin'], 'amount' => $row['amount'], 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    private function lockContract(string $tenantId, string $outletId, string $id): object
    {
        $contract = DB::table('installment_contracts')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('id', $id)->lockForUpdate()->first();
        abort_unless($contract !== null, 404);

        return $contract;
    }

    private function findOrFail(Request $request, string $id): object
    {
        $contract = DB::table('installment_contracts')->where('tenant_id', $request->attributes->get('tenant')->id)->where('outlet_id', $request->attributes->get('outlet')->id)->where('id', $id)->first();
        abort_unless($contract !== null, 404);

        return $contract;
    }

    private function account(string $tenantId, string $code, string $name, string $type, string $normal, $now): string
    {
        $id = DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->where('code', $code)->value('id');
        if ($id) {
            return $id;
        }
        $id = (string) Str::uuid();
        DB::table('chart_of_accounts')->insert(['id' => $id, 'tenant_id' => $tenantId, 'code' => $code, 'name' => $name, 'account_type' => $type, 'normal_balance' => $normal,
            'is_system' => true, 'allow_manual_posting' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);

        return $id;
    }

    /**
     * @param  list<array{0: string, 1: float|int, 2: float|int, 3: ?string}>  $lines  [akun, debit, kredit, pelanggan]
     */
    private function post(object $tenant, object $outlet, object $contract, string $key, string $description, array $lines, $now): void
    {
        if (abs(round(array_sum(array_column($lines, 1)), 2) - round(array_sum(array_column($lines, 2)), 2)) > 0.004) {
            throw ValidationException::withMessages(['journal' => 'Jurnal cicilan tidak seimbang.']);
        }
        $entryId = (string) Str::uuid();
        DB::table('journal_entries')->insert([
            'id' => $entryId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'entry_number' => 'JCS-'.$contract->contract_number.'-'.$key, 'entry_date' => $now->toDateString(), 'status' => 'posted', 'description' => $description,
            'source_type' => 'installment', 'source_id' => $contract->id, 'idempotency_key' => 'installment:'.$contract->id.':'.$key, 'posted_at' => $now, 'posted_by_user_id' => auth()->id(), 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach ($lines as [$accountId, $debit, $credit, $customerId]) {
            DB::table('journal_lines')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'journal_entry_id' => $entryId, 'account_id' => $accountId, 'customer_id' => $customerId,
                'description' => $description, 'debit' => round($debit, 2), 'credit' => round($credit, 2), 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    private function nextNumber(string $tenantId, string $outletId, $now): string
    {
        $scope = ['tenant_id' => $tenantId, 'outlet_id' => $outletId, 'document_type' => 'installment', 'period_key' => $now->format('Y')];
        $counter = DB::table('document_counters')->where($scope)->lockForUpdate()->first();
        if (! $counter) {
            DB::table('document_counters')->insertOrIgnore($scope + ['id' => (string) Str::uuid(), 'prefix' => 'AKD', 'next_number' => 1, 'padding' => 5, 'created_at' => $now, 'updated_at' => $now]);
            $counter = DB::table('document_counters')->where($scope)->lockForUpdate()->first();
        }
        DB::table('document_counters')->where('id', $counter->id)->update(['next_number' => $counter->next_number + 1, 'updated_at' => $now]);

        return ($counter->prefix ?: 'AKD').'/'.$scope['period_key'].'/'.str_pad((string) $counter->next_number, $counter->padding, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function audit(string $tenantId, string $outletId, string $action, string $subjectId, array $after, $now): void
    {
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'actor_user_id' => auth()->id(), 'action' => $action,
            'subject_type' => 'installment', 'subject_id' => $subjectId, 'after' => json_encode($after), 'occurred_at' => $now]);
    }
}
