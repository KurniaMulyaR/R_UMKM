<?php

namespace App\Http\Controllers;

use App\Models\AccountingPeriod;
use App\Support\InboxSettings;
use App\Support\RentalPricing;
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
 * Transaksi sewa alat: pesan (booking), serah terima, perpanjangan, pengembalian, dan penyelesaian deposit.
 *
 * Pembukuan: saat alat diambil, uang sewa dicatat sebagai pendapatan sewa (4020) dan deposit sebagai kewajiban titipan (2150).
 * Saat dikembalikan, deposit dilepas: denda dan ganti rugi menjadi pendapatan lain (4030), sisanya dikembalikan
 * atau kekurangannya ditagih (tunai, transfer, atau piutang pelanggan).
 */
class RentalController extends Controller
{
    private const CONDITIONS = ['good' => 'Baik', 'dirty' => 'Kotor / tidak lengkap', 'damaged_light' => 'Rusak ringan', 'damaged_heavy' => 'Rusak berat', 'lost' => 'Hilang'];

    private const STATUS_LABELS = ['booked' => 'Dipesan', 'active' => 'Disewa', 'completed' => 'Selesai', 'cancelled' => 'Dibatalkan'];

    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $now = now($tenant->timezone);
        $status = (string) $request->query('status', '');
        $rentals = DB::table('rentals')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)
            ->when($status !== '', fn ($query) => $query->where('status', $status))->orderByDesc('starts_at')->limit(200)->get()
            ->map(function ($rental) use ($tenant, $now) {
                $rental->is_late = $rental->status === 'active' && Carbon::parse($rental->due_at, $tenant->timezone)->lt($now);
                $rental->due_today = $rental->status === 'active' && Carbon::parse($rental->due_at, $tenant->timezone)->isSameDay($now) && ! $rental->is_late;

                return $rental;
            });
        $counts = [
            'late' => $rentals->where('is_late', true)->count(), 'dueToday' => $rentals->where('due_today', true)->count(),
            'active' => $rentals->where('status', 'active')->count(), 'booked' => $rentals->where('status', 'booked')->count(),
        ];

        return view('rentals.index', ['rentals' => $rentals, 'counts' => $counts, 'status' => $status, 'labels' => self::STATUS_LABELS]);
    }

    public function create(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $units = DB::table('rental_units')->join('rental_items', 'rental_items.id', '=', 'rental_units.rental_item_id')
            ->where('rental_units.tenant_id', $tenant->id)->where('rental_units.outlet_id', $outlet->id)->where('rental_units.status', 'available')->where('rental_items.is_active', true)
            ->orderBy('rental_items.name')->orderBy('rental_units.unit_code')
            ->get(['rental_units.id', 'rental_units.unit_code', 'rental_items.name', 'rental_items.rate_hour', 'rental_items.rate_day', 'rental_items.rate_week', 'rental_items.deposit_amount']);
        $customers = DB::table('customers')->where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('name')->get(['id', 'name']);

        return view('rentals.form', ['units' => $units, 'customers' => $customers, 'now' => now($tenant->timezone)->format('Y-m-d\TH:i')]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate([
            'customer_id' => ['nullable', 'uuid'], 'renter_name' => ['nullable', 'string', 'max:160'], 'renter_phone' => ['nullable', 'string', 'max:40'], 'collateral' => ['nullable', 'string', 'max:255'],
            'starts_at' => ['required', 'date'], 'due_at' => ['required', 'date', 'after:starts_at'], 'rate_basis' => ['required', 'in:auto,hour,day,week'],
            'units' => ['required', 'array', 'min:1', 'max:50'], 'units.*' => ['required', 'uuid', 'distinct'],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:99999999999'], 'notes' => ['nullable', 'string', 'max:2000'],
            'pickup_now' => ['nullable', 'boolean'], 'payment_method' => ['nullable', 'in:cash,bank_transfer'], 'pickup_condition_note' => ['nullable', 'string', 'max:2000'],
        ]);
        $customer = null;
        if (! empty($data['customer_id'])) {
            $customer = DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $data['customer_id'])->where('is_active', true)->first();
            abort_unless($customer !== null, 404);
        }
        $renterName = $customer->name ?? trim((string) ($data['renter_name'] ?? ''));
        if ($renterName === '') {
            throw ValidationException::withMessages(['renter_name' => 'Isi nama peminjam atau pilih pelanggan terdaftar.']);
        }
        $pickupNow = $request->boolean('pickup_now');
        if ($pickupNow && empty($data['payment_method'])) {
            throw ValidationException::withMessages(['payment_method' => 'Pilih metode pembayaran sewa dan deposit.']);
        }

        $id = DB::transaction(function () use ($tenant, $outlet, $data, $customer, $renterName, $pickupNow) {
            $now = now($tenant->timezone);
            $from = Carbon::parse($data['starts_at'], $tenant->timezone);
            $to = Carbon::parse($data['due_at'], $tenant->timezone);
            $units = $this->loadUnits($tenant->id, $outlet->id, $data['units']);
            $this->assertNoConflict($tenant, $data['units'], $from, $to, null);
            $quote = RentalPricing::quote($units, $data['rate_basis'], $from, $to);
            if ($quote['basis'] === '') {
                throw ValidationException::withMessages(['rate_basis' => 'Ada alat yang tidak punya tarif untuk dasar tarif ini. Pilih "Otomatis" atau dasar tarif lain.']);
            }
            $discount = round((float) ($data['discount'] ?? 0), 2);
            if ($discount > $quote['total']) {
                throw ValidationException::withMessages(['discount' => 'Diskon tidak boleh melebihi biaya sewa.']);
            }
            $id = (string) Str::uuid();
            DB::table('rentals')->insert([
                'id' => $id, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'rental_number' => $this->nextNumber($tenant->id, $outlet->id, $now), 'status' => 'booked',
                'customer_id' => $customer->id ?? null, 'renter_name' => $renterName, 'renter_phone' => $customer->phone ?? ($data['renter_phone'] ?? null), 'collateral' => $data['collateral'] ?? null,
                'starts_at' => $from, 'due_at' => $to, 'rate_basis' => $quote['basis'], 'rental_fee' => round($quote['total'] - $discount, 2), 'discount' => $discount,
                'deposit_held' => round((float) $units->sum('deposit_amount'), 2), 'notes' => $data['notes'] ?? null, 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($units as $unit) {
                $rate = RentalPricing::rate($unit, $quote['basis']);
                DB::table('rental_lines')->insert([
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'rental_id' => $id, 'rental_item_id' => $unit->item_id, 'rental_unit_id' => $unit->id, 'item_name' => $unit->name, 'unit_code' => $unit->unit_code,
                    'rate' => $rate, 'periods' => $quote['periods'], 'line_fee' => round($rate * $quote['periods'], 2), 'deposit_amount' => $unit->deposit_amount, 'replacement_value' => $unit->replacement_value,
                    'cleaning_fee' => $unit->cleaning_fee, 'late_fee_type' => $unit->late_fee_type, 'late_fee_value' => $unit->late_fee_value, 'late_grace_minutes' => $unit->late_grace_minutes, 'late_fee_max' => $unit->late_fee_max,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $this->audit($tenant->id, $outlet->id, 'rental.created', $id, ['units' => count($data['units']), 'fee' => round($quote['total'] - $discount, 2)], $now);
            if ($pickupNow) {
                $this->activate($tenant, $outlet, $id, $data['payment_method'], $data['pickup_condition_note'] ?? null);
            }

            return $id;
        });

        return redirect()->route('rentals.show', $id)->with('success', $pickupNow ? 'Sewa dimulai dan pembayaran dicatat.' : 'Pesanan sewa disimpan.');
    }

    public function show(Request $request, string $id): View
    {
        $tenant = $request->attributes->get('tenant');
        $rental = $this->findOrFail($request, $id);
        $lines = DB::table('rental_lines')->where('tenant_id', $tenant->id)->where('rental_id', $id)->orderBy('item_name')->orderBy('unit_code')->get();
        $now = now($tenant->timezone);
        $due = Carbon::parse($rental->due_at, $tenant->timezone);
        $lateMinutes = $rental->status === 'active' && $due->lt($now) ? (int) $due->diffInMinutes($now) : 0;
        $projectedLate = $rental->status === 'active' ? round($lines->sum(fn ($line) => RentalPricing::lateCharge($line, $rental->rate_basis, $due, $now)), 2) : 0.0;
        $history = DB::table('rentals')->where('tenant_id', $tenant->id)->where('status', 'completed')->where('id', '!=', $id)
            ->where(fn ($query) => $query->when($rental->customer_id, fn ($q) => $q->where('customer_id', $rental->customer_id))->when(! $rental->customer_id && $rental->renter_phone, fn ($q) => $q->where('renter_phone', $rental->renter_phone)))
            ->when(! $rental->customer_id && ! $rental->renter_phone, fn ($query) => $query->whereRaw('1 = 0'))
            ->get(['late_fee', 'condition_charges']);

        return view('rentals.show', [
            'rental' => $rental, 'lines' => $lines, 'conditions' => self::CONDITIONS, 'labels' => self::STATUS_LABELS, 'lateMinutes' => $lateMinutes, 'projectedLate' => $projectedLate,
            'customers' => $rental->customer_id ? collect() : DB::table('customers')->where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'priorLate' => $history->where('late_fee', '>', 0)->count(), 'priorDamaged' => $history->where('condition_charges', '>', 0)->count(), 'priorTotal' => $history->count(),
            'now' => $now->format('Y-m-d\TH:i'), 'whatsappReady' => InboxSettings::isReady(InboxSettings::find($tenant->id)),
        ]);
    }

    public function print(Request $request, string $id): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $rental = $this->findOrFail($request, $id);
        abort_if($rental->status === 'cancelled', 422, 'Sewa yang dibatalkan tidak bisa dicetak.');
        $lines = DB::table('rental_lines')->where('tenant_id', $tenant->id)->where('rental_id', $id)->orderBy('item_name')->orderBy('unit_code')->get();

        return view('documents.rental', ['tenant' => $tenant, 'outlet' => $outlet, 'rental' => $rental, 'lines' => $lines, 'number' => $rental->rental_number, 'backUrl' => route('rentals.show', $id), 'conditions' => self::CONDITIONS]);
    }

    /** Sends the return reminder through the official WhatsApp API (approved template). */
    public function remind(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $rental = $this->findOrFail($request, $id);
        abort_unless(in_array($rental->status, ['booked', 'active'], true), 404);
        $customer = $rental->customer_id ? DB::table('customers')->where('id', $rental->customer_id)->first() : null;
        $phone = $rental->renter_phone ?: ($customer->phone ?? '');
        $setting = InboxSettings::find($tenant->id);
        try {
            if ($setting === null) {
                throw new RuntimeException('WhatsApp resmi belum diatur di Pengaturan WhatsApp.');
            }
            WhatsAppReminder::send($setting, $tenant->id, $customer->id ?? null, $rental->renter_name, (string) $phone, $setting->reminder_rental_template,
                WhatsAppReminder::rentalParams($tenant, $rental, WhatsAppReminder::rentalItemsSummary($tenant->id, $id), now($tenant->timezone)), $request->user()->id);
        } catch (RuntimeException $exception) {
            return redirect()->route('rentals.show', $id)->withErrors(['phone' => $exception->getMessage()]);
        }

        return redirect()->route('rentals.show', $id)->with('success', 'Pengingat terkirim ke '.$rental->renter_name.' lewat WhatsApp.');
    }

    public function pickup(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['payment_method' => ['required', 'in:cash,bank_transfer'], 'pickup_condition_note' => ['nullable', 'string', 'max:2000']]);
        DB::transaction(fn () => $this->activate($tenant, $outlet, $id, $data['payment_method'], $data['pickup_condition_note'] ?? null));

        return redirect()->route('rentals.show', $id)->with('success', 'Alat diserahkan dan pembayaran dicatat.');
    }

    public function extend(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['due_at' => ['required', 'date'], 'payment_method' => ['required', 'in:cash,bank_transfer']]);

        DB::transaction(function () use ($tenant, $outlet, $id, $data) {
            $rental = $this->lockRental($tenant->id, $outlet->id, $id);
            abort_unless($rental->status === 'active', 422, 'Hanya sewa yang sedang berjalan yang bisa diperpanjang.');
            $now = now($tenant->timezone);
            $oldDue = Carbon::parse($rental->due_at, $tenant->timezone);
            $newDue = Carbon::parse($data['due_at'], $tenant->timezone);
            if ($newDue->lte($oldDue)) {
                throw ValidationException::withMessages(['due_at' => 'Tanggal kembali baru harus setelah tanggal kembali sekarang.']);
            }
            $lines = DB::table('rental_lines')->where('tenant_id', $tenant->id)->where('rental_id', $id)->lockForUpdate()->get();
            $this->assertNoConflict($tenant, $lines->pluck('rental_unit_id')->all(), $oldDue, $newDue, $id);
            $periods = RentalPricing::periods($rental->rate_basis, $oldDue, $newDue);
            $extra = round($lines->sum(fn ($line) => (float) $line->rate * $periods), 2);
            foreach ($lines as $line) {
                DB::table('rental_lines')->where('id', $line->id)->update(['periods' => $line->periods + $periods, 'line_fee' => round((float) $line->line_fee + (float) $line->rate * $periods, 2), 'updated_at' => $now]);
            }
            DB::table('rentals')->where('id', $id)->update(['due_at' => $newDue, 'rental_fee' => round((float) $rental->rental_fee + $extra, 2), 'updated_at' => $now]);
            $account = $this->tenderAccount($tenant->id, $outlet->id, $data['payment_method']);
            $shiftId = $data['payment_method'] === 'cash' ? $this->requireOpenShift($tenant->id, $outlet->id) : null;
            AccountingPeriod::assertOpen($tenant->id, $now);
            $this->journal($tenant, $outlet, $rental, 'extend:'.$newDue->timestamp, 'X'.$newDue->format('ymdHi'), 'Perpanjangan sewa '.$rental->rental_number, [
                [$account, $extra, 0, null], [$this->account($tenant->id, '4020', 'Pendapatan Sewa', 'revenue', 'credit', $now), 0, $extra, null],
            ], $now, $shiftId);
            $this->audit($tenant->id, $outlet->id, 'rental.extended', $id, ['due_at' => $newDue->toDateTimeString(), 'extra' => $extra], $now);
        });

        return redirect()->route('rentals.show', $id)->with('success', 'Sewa diperpanjang dan tambahan biaya dicatat.');
    }

    public function cancel(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        DB::transaction(function () use ($tenant, $outlet, $id, $data) {
            $rental = $this->lockRental($tenant->id, $outlet->id, $id);
            abort_unless($rental->status === 'booked', 422, 'Hanya pesanan yang belum diambil yang bisa dibatalkan.');
            $now = now($tenant->timezone);
            DB::table('rentals')->where('id', $id)->update(['status' => 'cancelled', 'cancel_reason' => $data['reason'], 'updated_at' => $now]);
            $this->audit($tenant->id, $outlet->id, 'rental.cancelled', $id, ['reason' => $data['reason']], $now);
        });

        return redirect()->route('rentals.show', $id)->with('success', 'Pesanan sewa dibatalkan.');
    }

    public function complete(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate([
            'returned_at' => ['nullable', 'date'], 'settle_method' => ['nullable', 'in:cash,bank_transfer,credit'], 'customer_id' => ['nullable', 'uuid'],
            'lines' => ['required', 'array', 'min:1'], 'lines.*.condition' => ['required', 'in:'.implode(',', array_keys(self::CONDITIONS))],
            'lines.*.repair_cost' => ['nullable', 'numeric', 'min:0', 'max:99999999999'], 'lines.*.damage_percent' => ['nullable', 'numeric', 'min:1', 'max:100'], 'lines.*.note' => ['nullable', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($tenant, $outlet, $id, $data) {
            $rental = $this->lockRental($tenant->id, $outlet->id, $id);
            abort_unless($rental->status === 'active', 422, 'Hanya sewa yang sedang berjalan yang bisa diselesaikan.');
            $now = now($tenant->timezone);
            $returned = ! empty($data['returned_at']) ? Carbon::parse($data['returned_at'], $tenant->timezone) : $now;
            $due = Carbon::parse($rental->due_at, $tenant->timezone);
            $lines = DB::table('rental_lines')->where('tenant_id', $tenant->id)->where('rental_id', $id)->lockForUpdate()->get();
            if (count($data['lines']) !== $lines->count() || $lines->contains(fn ($line) => ! isset($data['lines'][$line->id]))) {
                throw ValidationException::withMessages(['lines' => 'Periksa kondisi setiap alat yang dikembalikan.']);
            }

            $lateTotal = 0.0;
            $conditionTotal = 0.0;
            foreach ($lines as $line) {
                $input = $data['lines'][$line->id];
                $late = RentalPricing::lateCharge($line, $rental->rate_basis, $due, $returned);
                $condition = match ($input['condition']) {
                    'dirty' => (float) $line->cleaning_fee,
                    'damaged_light' => round((float) ($input['repair_cost'] ?? 0), 2),
                    'damaged_heavy' => round((float) $line->replacement_value * (float) ($input['damage_percent'] ?? 50) / 100, 2),
                    'lost' => (float) $line->replacement_value,
                    default => 0.0,
                };
                $lateTotal += $late;
                $conditionTotal += $condition;
                DB::table('rental_lines')->where('id', $line->id)->update(['return_condition' => $input['condition'], 'return_note' => $input['note'] ?? null, 'late_charge' => $late, 'condition_charge' => $condition, 'updated_at' => $now]);
                $unitStatus = match ($input['condition']) {
                    'damaged_light', 'damaged_heavy' => 'damaged', 'lost' => 'lost', default => 'available',
                };
                DB::table('rental_units')->where('id', $line->rental_unit_id)->update(['status' => $unitStatus, 'updated_at' => $now]);
            }
            $charges = round($lateTotal + $conditionTotal, 2);
            $deposit = (float) $rental->deposit_held;
            $refund = max(0.0, round($deposit - $charges, 2));
            $shortfall = max(0.0, round($charges - $deposit, 2));
            $method = $data['settle_method'] ?? null;
            $customerId = $rental->customer_id ?: ($data['customer_id'] ?? null);
            if (($refund > 0 || $shortfall > 0) && ! $method) {
                throw ValidationException::withMessages(['settle_method' => 'Pilih cara mengembalikan sisa deposit atau menagih kekurangan.']);
            }
            if ($method === 'credit') {
                if ($refund > 0) {
                    throw ValidationException::withMessages(['settle_method' => 'Sisa deposit tidak bisa dikembalikan lewat piutang. Pilih tunai atau transfer.']);
                }
                if (! $customerId || ! DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $customerId)->where('is_active', true)->exists()) {
                    throw ValidationException::withMessages(['customer_id' => 'Piutang sewa butuh pelanggan terdaftar.']);
                }
            }

            AccountingPeriod::assertOpen($tenant->id, $now);
            $revenue = $this->account($tenant->id, '4030', 'Pendapatan Denda & Ganti Rugi Sewa', 'revenue', 'credit', $now);
            $depositAccount = $this->account($tenant->id, '2150', 'Titipan Deposit Sewa', 'liability', 'credit', $now);
            $journalLines = [];
            if ($deposit > 0) {
                $journalLines[] = [$depositAccount, $deposit, 0, null];
            }
            if ($charges > 0) {
                $journalLines[] = [$revenue, 0, $charges, null];
            }
            $shiftId = null;
            if ($refund > 0) {
                $shiftId = $method === 'cash' ? $this->requireOpenShift($tenant->id, $outlet->id) : null;
                $journalLines[] = [$this->tenderAccount($tenant->id, $outlet->id, $method), 0, $refund, null];
            }
            if ($shortfall > 0) {
                if ($method === 'credit') {
                    $journalLines[] = [$this->account($tenant->id, '1200', 'Piutang Pelanggan', 'asset', 'debit', $now), $shortfall, 0, $customerId];
                } else {
                    $shiftId = $method === 'cash' ? $this->requireOpenShift($tenant->id, $outlet->id) : null;
                    $journalLines[] = [$this->tenderAccount($tenant->id, $outlet->id, $method), $shortfall, 0, null];
                }
            }
            $entryId = $journalLines ? $this->journal($tenant, $outlet, $rental, 'settle', 'S', 'Penyelesaian sewa '.$rental->rental_number, $journalLines, $now, $shiftId) : null;

            DB::table('rentals')->where('id', $id)->update([
                'status' => 'completed', 'returned_at' => $returned, 'late_fee' => round($lateTotal, 2), 'condition_charges' => round($conditionTotal, 2), 'deposit_refunded' => $refund,
                'extra_collected' => $shortfall, 'settle_method' => $method, 'customer_id' => $customerId, 'updated_at' => $now,
            ]);
            $this->audit($tenant->id, $outlet->id, 'rental.completed', $id, ['late' => round($lateTotal, 2), 'condition' => round($conditionTotal, 2), 'refund' => $refund, 'shortfall' => $shortfall, 'journal' => $entryId], $now);
        });

        return redirect()->route('rentals.show', $id)->with('success', 'Pengembalian dicatat dan deposit diselesaikan.');
    }

    public function report(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')) ? (string) $request->query('month') : now($tenant->timezone)->format('Y-m');
        $start = Carbon::parse($month.'-01', $tenant->timezone)->startOfMonth();
        $end = (clone $start)->endOfMonth();
        $periodMinutes = max(1, $start->diffInMinutes($end));

        $rows = DB::table('rental_lines')->join('rentals', 'rentals.id', '=', 'rental_lines.rental_id')->join('rental_items', 'rental_items.id', '=', 'rental_lines.rental_item_id')
            ->where('rentals.tenant_id', $tenant->id)->where('rentals.outlet_id', $outlet->id)->whereIn('rentals.status', ['active', 'completed'])
            ->where('rentals.picked_up_at', '>=', $start)->where('rentals.picked_up_at', '<=', $end)
            ->get(['rental_items.id as item_id', 'rental_items.name', 'rental_lines.line_fee', 'rental_lines.late_charge', 'rental_lines.condition_charge', 'rentals.picked_up_at', 'rentals.returned_at', 'rentals.due_at'])
            ->groupBy('item_id')->map(function ($group) use ($tenant, $periodMinutes, $start, $end) {
                $usedMinutes = $group->sum(function ($row) use ($tenant, $start, $end) {
                    $from = Carbon::parse($row->picked_up_at, $tenant->timezone);
                    $to = Carbon::parse($row->returned_at ?: $row->due_at, $tenant->timezone);

                    return max(0, $from->max($start)->diffInMinutes($to->min($end), false));
                });
                $unitCount = DB::table('rental_units')->where('tenant_id', $tenant->id)->where('rental_item_id', $group->first()->item_id)->count();

                return (object) ['name' => $group->first()->name, 'rentals' => $group->count(), 'revenue' => (float) $group->sum('line_fee'), 'late' => (float) $group->sum('late_charge'),
                    'damage' => (float) $group->sum('condition_charge'), 'utilization' => $unitCount > 0 ? round($usedMinutes / ($periodMinutes * $unitCount) * 100, 1) : 0.0];
            })->sortByDesc('revenue')->values();
        $out = DB::table('rental_lines')->join('rentals', 'rentals.id', '=', 'rental_lines.rental_id')->where('rentals.tenant_id', $tenant->id)->where('rentals.outlet_id', $outlet->id)->where('rentals.status', 'active')
            ->orderBy('rentals.due_at')->get(['rental_lines.item_name', 'rental_lines.unit_code', 'rentals.renter_name', 'rentals.due_at', 'rentals.id as rental_id']);

        return view('rentals.report', ['rows' => $rows, 'out' => $out, 'month' => $month, 'monthLabel' => $start->locale('id')->translatedFormat('F Y')]);
    }

    private function activate(object $tenant, object $outlet, string $id, string $method, ?string $note): void
    {
        $rental = $this->lockRental($tenant->id, $outlet->id, $id);
        abort_unless($rental->status === 'booked', 422, 'Hanya pesanan yang belum diambil yang bisa dimulai.');
        $now = now($tenant->timezone);
        $lines = DB::table('rental_lines')->where('tenant_id', $tenant->id)->where('rental_id', $id)->get();
        foreach ($lines as $line) {
            $unit = DB::table('rental_units')->where('tenant_id', $tenant->id)->where('id', $line->rental_unit_id)->lockForUpdate()->first();
            if (! $unit || $unit->status !== 'available') {
                throw ValidationException::withMessages(['units' => 'Unit '.$line->unit_code.' tidak tersedia (status: '.($unit->status ?? 'hilang').').']);
            }
            $busy = DB::table('rental_lines')->join('rentals', 'rentals.id', '=', 'rental_lines.rental_id')->where('rental_lines.rental_unit_id', $line->rental_unit_id)->where('rentals.status', 'active')->where('rentals.id', '!=', $id)->exists();
            if ($busy) {
                throw ValidationException::withMessages(['units' => 'Unit '.$line->unit_code.' belum dikembalikan oleh penyewa sebelumnya.']);
            }
        }
        $fee = round((float) $rental->rental_fee, 2);
        $deposit = round((float) $rental->deposit_held, 2);
        $account = $this->tenderAccount($tenant->id, $outlet->id, $method);
        $shiftId = $method === 'cash' ? $this->requireOpenShift($tenant->id, $outlet->id) : null;
        AccountingPeriod::assertOpen($tenant->id, $now);
        $journalLines = [[$account, $fee + $deposit, 0, null]];
        if ($fee > 0) {
            $journalLines[] = [$this->account($tenant->id, '4020', 'Pendapatan Sewa', 'revenue', 'credit', $now), 0, $fee, null];
        }
        if ($deposit > 0) {
            $journalLines[] = [$this->account($tenant->id, '2150', 'Titipan Deposit Sewa', 'liability', 'credit', $now), 0, $deposit, null];
        }
        if ($fee + $deposit > 0) {
            $this->journal($tenant, $outlet, $rental, 'pickup', 'P', 'Serah terima sewa '.$rental->rental_number, $journalLines, $now, $shiftId);
        }
        DB::table('rentals')->where('id', $id)->update(['status' => 'active', 'picked_up_at' => $now, 'pickup_method' => $method, 'pickup_condition_note' => $note ?? $rental->pickup_condition_note, 'updated_at' => $now]);
        $this->audit($tenant->id, $outlet->id, 'rental.picked_up', $id, ['fee' => $fee, 'deposit' => $deposit, 'method' => $method], $now);
    }

    /**
     * @param  list<string>  $unitIds
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function loadUnits(string $tenantId, string $outletId, array $unitIds)
    {
        $units = DB::table('rental_units')->join('rental_items', 'rental_items.id', '=', 'rental_units.rental_item_id')->where('rental_units.tenant_id', $tenantId)->where('rental_units.outlet_id', $outletId)
            ->whereIn('rental_units.id', $unitIds)->where('rental_items.is_active', true)
            ->get(['rental_units.id', 'rental_units.unit_code', 'rental_units.status', 'rental_items.id as item_id', 'rental_items.name', 'rental_items.rate_hour', 'rental_items.rate_day', 'rental_items.rate_week',
                'rental_items.deposit_amount', 'rental_items.replacement_value', 'rental_items.cleaning_fee', 'rental_items.late_fee_type', 'rental_items.late_fee_value', 'rental_items.late_grace_minutes', 'rental_items.late_fee_max']);
        if ($units->count() !== count($unitIds)) {
            throw ValidationException::withMessages(['units' => 'Ada unit yang tidak ditemukan atau alatnya tidak aktif.']);
        }
        $unavailable = $units->firstWhere('status', '!=', 'available');
        if ($unavailable) {
            throw ValidationException::withMessages(['units' => 'Unit '.$unavailable->unit_code.' sedang tidak tersedia (perawatan, rusak, atau hilang).']);
        }

        return $units;
    }

    /**
     * Unit yang sedang disewa tetap terpakai sampai dikembalikan, meski sudah lewat jatuh tempo.
     *
     * @param  list<string>  $unitIds
     */
    private function assertNoConflict(object $tenant, array $unitIds, Carbon $from, Carbon $to, ?string $exceptRentalId): void
    {
        $now = now($tenant->timezone);
        $rows = DB::table('rental_lines')->join('rentals', 'rentals.id', '=', 'rental_lines.rental_id')->where('rentals.tenant_id', $tenant->id)->whereIn('rental_lines.rental_unit_id', $unitIds)
            ->whereIn('rentals.status', ['booked', 'active'])->when($exceptRentalId, fn ($query) => $query->where('rentals.id', '!=', $exceptRentalId))
            ->get(['rental_lines.unit_code', 'rentals.status', 'rentals.starts_at', 'rentals.due_at', 'rentals.rental_number']);
        foreach ($rows as $row) {
            $rowStart = Carbon::parse($row->starts_at, $tenant->timezone);
            $rowEnd = Carbon::parse($row->due_at, $tenant->timezone);
            if ($row->status === 'active' && $rowEnd->lt($now)) {
                $rowEnd = $now;
            }
            if ($rowStart->lt($to) && $rowEnd->gt($from)) {
                throw ValidationException::withMessages(['units' => 'Unit '.$row->unit_code.' bentrok dengan sewa '.$row->rental_number.' ('.$rowStart->format('d/m H:i').' - '.$rowEnd->format('d/m H:i').').']);
            }
        }
    }

    private function lockRental(string $tenantId, string $outletId, string $id): object
    {
        $rental = DB::table('rentals')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('id', $id)->lockForUpdate()->first();
        abort_unless($rental !== null, 404);

        return $rental;
    }

    private function findOrFail(Request $request, string $id): object
    {
        $rental = DB::table('rentals')->where('tenant_id', $request->attributes->get('tenant')->id)->where('outlet_id', $request->attributes->get('outlet')->id)->where('id', $id)->first();
        abort_unless($rental !== null, 404);

        return $rental;
    }

    private function requireOpenShift(string $tenantId, string $outletId): string
    {
        $shiftId = DB::table('cash_shifts')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('cashier_user_id', auth()->id())->where('status', 'open')->value('id');
        if (! $shiftId) {
            throw ValidationException::withMessages(['shift' => 'Buka shift kasir dulu untuk transaksi tunai.']);
        }

        return $shiftId;
    }

    private function tenderAccount(string $tenantId, string $outletId, string $method): string
    {
        $account = DB::table('cash_accounts')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('type', $method === 'cash' ? 'cash' : 'bank')->where('is_active', true)->value('chart_account_id');
        if (! $account) {
            throw ValidationException::withMessages(['payment_method' => 'Akun kas atau bank belum disiapkan.']);
        }

        return $account;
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
    private function journal(object $tenant, object $outlet, object $rental, string $key, string $suffix, string $description, array $lines, $now, ?string $shiftId): string
    {
        $debit = round(array_sum(array_column($lines, 1)), 2);
        $credit = round(array_sum(array_column($lines, 2)), 2);
        if (abs($debit - $credit) > 0.004) {
            throw ValidationException::withMessages(['journal' => 'Jurnal sewa tidak seimbang.']);
        }
        $entryId = (string) Str::uuid();
        DB::table('journal_entries')->insert([
            'id' => $entryId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'entry_number' => 'JSW-'.$rental->rental_number.'-'.$suffix, 'entry_date' => $now->toDateString(), 'status' => 'posted',
            'description' => $description, 'source_type' => 'rental', 'source_id' => $rental->id, 'idempotency_key' => 'rental:'.$rental->id.':'.$key, 'cash_shift_id' => $shiftId,
            'posted_at' => $now, 'posted_by_user_id' => auth()->id(), 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach ($lines as [$accountId, $debitAmount, $creditAmount, $customerId]) {
            DB::table('journal_lines')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'journal_entry_id' => $entryId, 'account_id' => $accountId, 'customer_id' => $customerId,
                'description' => $description, 'debit' => round($debitAmount, 2), 'credit' => round($creditAmount, 2), 'created_at' => $now, 'updated_at' => $now]);
        }

        return $entryId;
    }

    private function nextNumber(string $tenantId, string $outletId, $now): string
    {
        $scope = ['tenant_id' => $tenantId, 'outlet_id' => $outletId, 'document_type' => 'rental', 'period_key' => $now->format('Y')];
        $counter = DB::table('document_counters')->where($scope)->lockForUpdate()->first();
        if (! $counter) {
            DB::table('document_counters')->insertOrIgnore($scope + ['id' => (string) Str::uuid(), 'prefix' => 'SEW', 'next_number' => 1, 'padding' => 5, 'created_at' => $now, 'updated_at' => $now]);
            $counter = DB::table('document_counters')->where($scope)->lockForUpdate()->first();
        }
        DB::table('document_counters')->where('id', $counter->id)->update(['next_number' => $counter->next_number + 1, 'updated_at' => $now]);

        return ($counter->prefix ?: 'SEW').'/'.$scope['period_key'].'/'.str_pad((string) $counter->next_number, $counter->padding, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function audit(string $tenantId, string $outletId, string $action, string $rentalId, array $after, $now): void
    {
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'actor_user_id' => auth()->id(), 'action' => $action,
            'subject_type' => 'rental', 'subject_id' => $rentalId, 'after' => json_encode($after), 'occurred_at' => $now]);
    }
}
