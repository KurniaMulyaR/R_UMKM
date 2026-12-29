<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Master alat sewa: jenis alat (tarif, deposit, aturan denda) dan unit fisiknya.
 * Status "disewa" dan "dipesan" tidak disimpan di unit, tetapi dihitung dari transaksi sewa yang berjalan.
 */
class RentalItemController extends Controller
{
    public const UNIT_STATUSES = ['available' => 'Tersedia', 'maintenance' => 'Perawatan', 'damaged' => 'Rusak', 'lost' => 'Hilang'];

    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $items = DB::table('rental_items')->where('tenant_id', $tenant->id)->orderByDesc('is_active')->orderBy('name')->get();
        $units = DB::table('rental_units')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->orderBy('unit_code')->get()->groupBy('rental_item_id');
        $busy = DB::table('rental_lines')->join('rentals', 'rentals.id', '=', 'rental_lines.rental_id')->where('rentals.tenant_id', $tenant->id)->where('rentals.outlet_id', $outlet->id)
            ->where('rentals.status', 'active')->pluck('rentals.rental_number', 'rental_lines.rental_unit_id');

        return view('rentals.items', ['assets' => DB::table('business_assets')->where('tenant_id', $tenant->id)->whereIn('status', ['active', 'inactive'])->orderBy('name')->get(['id', 'code', 'name']), 'items' => $items, 'units' => $units, 'busy' => $busy, 'statuses' => self::UNIT_STATUSES]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $this->validated($request);
        $request->validate(['initial_units' => ['nullable', 'integer', 'min:0', 'max:100']]);
        $data['initial_units'] = (int) $request->input('initial_units', 0);

        DB::transaction(function () use ($tenant, $outlet, $data) {
            $now = now($tenant->timezone);
            $itemId = (string) Str::uuid();
            $code = ($data['code'] ?? '') !== '' ? $data['code'] : $this->nextItemCode($tenant->id);
            if (DB::table('rental_items')->where('tenant_id', $tenant->id)->where('code', $code)->exists()) {
                throw ValidationException::withMessages(['code' => 'Kode alat sudah dipakai.']);
            }
            DB::table('rental_items')->insert($this->row($data) + ['id' => $itemId, 'tenant_id' => $tenant->id, 'code' => $code, 'created_at' => $now, 'updated_at' => $now]);
            for ($i = 1; $i <= $data['initial_units']; $i++) {
                $this->insertUnit($tenant->id, $outlet->id, $itemId, $code, null, null, $now);
            }
            $this->audit($tenant->id, $outlet->id, 'rental_item.created', $itemId, ['code' => $code, 'units' => $data['initial_units']], $now);
        });

        return redirect()->route('rentals.items')->with('success', 'Alat sewa disimpan.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $this->validated($request);
        $item = DB::table('rental_items')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($item !== null, 404);
        $now = now($tenant->timezone);
        DB::table('rental_items')->where('id', $id)->update($this->row($data) + ['updated_at' => $now]);
        $this->audit($tenant->id, $outlet->id, 'rental_item.updated', $id, ['code' => $item->code], $now);

        return redirect()->route('rentals.items')->with('success', 'Alat sewa diperbarui. Transaksi yang sudah berjalan tetap memakai tarif lamanya.');
    }

    public function storeUnit(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['unit_code' => ['nullable', 'string', 'max:60'], 'serial_number' => ['nullable', 'string', 'max:120'], 'condition_note' => ['nullable', 'string', 'max:255']]);
        $item = DB::table('rental_items')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($item !== null, 404);
        $now = now($tenant->timezone);
        if (! empty($data['unit_code']) && DB::table('rental_units')->where('tenant_id', $tenant->id)->where('unit_code', $data['unit_code'])->exists()) {
            throw ValidationException::withMessages(['unit_code' => 'Kode unit sudah dipakai.']);
        }
        $this->insertUnit($tenant->id, $outlet->id, $id, $item->code, $data['unit_code'] ?? null, $data, $now);

        return redirect()->route('rentals.items')->with('success', 'Unit ditambahkan.');
    }

    /** Menautkan unit sewa ke satu aset usaha agar daftar aset dan sewa alat satu data. */
    public function linkAsset(Request $request, string $unitId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['business_asset_id' => ['nullable', \Illuminate\Validation\Rule::exists('business_assets', 'id')->where('tenant_id', $tenant->id)->whereIn('status', ['active', 'inactive'])]]);
        $unit = DB::table('rental_units')->where('tenant_id', $tenant->id)->where('id', $unitId)->first();
        abort_unless($unit !== null, 404);
        $assetId = $data['business_asset_id'] ?? null;
        if ($assetId && DB::table('rental_units')->where('business_asset_id', $assetId)->where('id', '!=', $unitId)->exists()) {
            throw ValidationException::withMessages(['business_asset_id' => 'Aset ini sudah ditautkan ke unit sewa lain.']);
        }
        DB::table('rental_units')->where('id', $unitId)->update(['business_asset_id' => $assetId, 'updated_at' => now($tenant->timezone)]);

        return redirect()->route('rentals.items')->with('success', $assetId ? 'Unit ditautkan ke aset.' : 'Tautan aset dilepas.');
    }

    public function setUnitStatus(Request $request, string $unitId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['status' => ['required', 'in:'.implode(',', array_keys(self::UNIT_STATUSES))], 'condition_note' => ['nullable', 'string', 'max:255']]);

        DB::transaction(function () use ($tenant, $outlet, $unitId, $data) {
            $unit = DB::table('rental_units')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('id', $unitId)->lockForUpdate()->first();
            abort_unless($unit !== null, 404);
            $rented = DB::table('rental_lines')->join('rentals', 'rentals.id', '=', 'rental_lines.rental_id')->where('rental_lines.rental_unit_id', $unitId)->where('rentals.status', 'active')->exists();
            if ($rented && $data['status'] !== 'available') {
                throw ValidationException::withMessages(['status' => 'Unit sedang disewa. Selesaikan pengembaliannya dulu.']);
            }
            $now = now($tenant->timezone);
            DB::table('rental_units')->where('id', $unitId)->update(['status' => $data['status'], 'condition_note' => $data['condition_note'] ?? $unit->condition_note, 'updated_at' => $now]);
            $this->audit($tenant->id, $outlet->id, 'rental_unit.status', $unitId, ['from' => $unit->status, 'to' => $data['status']], $now);
        });

        return redirect()->route('rentals.items')->with('success', 'Status unit diperbarui.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:40'], 'name' => ['required', 'string', 'max:160'], 'category' => ['nullable', 'string', 'max:80'], 'description' => ['nullable', 'string', 'max:2000'],
            'rate_hour' => ['nullable', 'numeric', 'min:0', 'max:99999999999'], 'rate_day' => ['nullable', 'numeric', 'min:0', 'max:99999999999'], 'rate_week' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'deposit_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999999'], 'replacement_value' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'late_fee_type' => ['required', 'in:none,fixed,percent'], 'late_fee_value' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'late_grace_minutes' => ['nullable', 'integer', 'min:0', 'max:100000'], 'late_fee_max' => ['nullable', 'numeric', 'min:0', 'max:99999999999'], 'cleaning_fee' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
        ]);
        if (! collect(['rate_hour', 'rate_day', 'rate_week'])->contains(fn ($key) => ($data[$key] ?? '') !== '' && (float) $data[$key] > 0)) {
            throw ValidationException::withMessages(['rate_day' => 'Isi minimal satu tarif (per jam, hari, atau minggu).']);
        }
        if ($data['late_fee_type'] === 'percent' && (float) ($data['late_fee_value'] ?? 0) > 100) {
            throw ValidationException::withMessages(['late_fee_value' => 'Denda persen tidak boleh lebih dari 100.']);
        }
        $data['is_active'] = $request->boolean('is_active', true);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function row(array $data): array
    {
        $rate = fn (string $key) => ($data[$key] ?? '') !== '' && (float) $data[$key] > 0 ? round((float) $data[$key], 2) : null;

        return [
            'name' => $data['name'], 'category' => $data['category'] ?? null, 'description' => $data['description'] ?? null,
            'rate_hour' => $rate('rate_hour'), 'rate_day' => $rate('rate_day'), 'rate_week' => $rate('rate_week'),
            'deposit_amount' => round((float) ($data['deposit_amount'] ?? 0), 2), 'replacement_value' => round((float) ($data['replacement_value'] ?? 0), 2),
            'late_fee_type' => $data['late_fee_type'], 'late_fee_value' => $data['late_fee_type'] === 'none' ? 0 : round((float) ($data['late_fee_value'] ?? 0), 2),
            'late_grace_minutes' => (int) ($data['late_grace_minutes'] ?? 0), 'late_fee_max' => ($data['late_fee_max'] ?? '') !== '' ? round((float) $data['late_fee_max'], 2) : null,
            'cleaning_fee' => round((float) ($data['cleaning_fee'] ?? 0), 2), 'is_active' => $data['is_active'],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $extra
     */
    private function insertUnit(string $tenantId, string $outletId, string $itemId, string $itemCode, ?string $code, ?array $extra, $now): void
    {
        if (! $code) {
            $count = DB::table('rental_units')->where('tenant_id', $tenantId)->where('rental_item_id', $itemId)->count();
            do {
                $count++;
                $code = $itemCode.'-'.str_pad((string) $count, 2, '0', STR_PAD_LEFT);
            } while (DB::table('rental_units')->where('tenant_id', $tenantId)->where('unit_code', $code)->exists());
        }
        DB::table('rental_units')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'rental_item_id' => $itemId, 'unit_code' => $code,
            'serial_number' => $extra['serial_number'] ?? null, 'condition_note' => $extra['condition_note'] ?? null, 'status' => 'available', 'created_at' => $now, 'updated_at' => $now]);
    }

    private function nextItemCode(string $tenantId): string
    {
        $number = DB::table('rental_items')->where('tenant_id', $tenantId)->count();
        do {
            $number++;
            $code = 'ALT-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT);
        } while (DB::table('rental_items')->where('tenant_id', $tenantId)->where('code', $code)->exists());

        return $code;
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function audit(string $tenantId, string $outletId, string $action, string $subjectId, array $after, $now): void
    {
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'actor_user_id' => auth()->id(), 'action' => $action,
            'subject_type' => 'rental', 'subject_id' => $subjectId, 'after' => json_encode($after), 'occurred_at' => $now]);
    }
}
