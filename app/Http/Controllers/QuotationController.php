<?php

namespace App\Http\Controllers;

use App\Services\Terbilang;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Penawaran harga (quotation). Penawaran tidak menyentuh stok maupun jurnal.
 * Baru saat dikonversi, penawaran menjadi penjualan kredit (piutang) lewat mesin checkout yang sama
 * dengan kasir, dengan harga persis seperti yang ditawarkan.
 */
class QuotationController extends Controller
{
    private const EDITABLE = ['draft', 'sent'];

    private const TRANSITIONS = [
        'draft' => ['sent', 'cancelled'],
        'sent' => ['accepted', 'rejected', 'cancelled'],
        'accepted' => ['rejected', 'cancelled'],
    ];

    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $status = (string) $request->query('status', '');
        $quotations = DB::table('quotations')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->orderByDesc('quotation_date')->orderByDesc('created_at')->limit(200)->get()
            ->map(function ($quotation) use ($tenant) {
                $quotation->is_expired = self::isExpired($quotation, $tenant);

                return $quotation;
            });

        return view('quotations.index', compact('quotations', 'status'));
    }

    public function create(Request $request): View
    {
        return $this->form($request, null);
    }

    public function edit(Request $request, string $id): View
    {
        $quotation = $this->findOrFail($request, $id);
        abort_unless(in_array($quotation->status, self::EDITABLE, true), 422, 'Penawaran yang sudah diterima, ditolak, atau dikonversi tidak bisa diubah.');

        return $this->form($request, $quotation);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $this->validated($request);

        $id = DB::transaction(function () use ($tenant, $outlet, $data) {
            $now = now($tenant->timezone);
            $id = (string) Str::uuid();
            $lines = $this->resolveLines($tenant->id, $data['lines']);
            $totals = $this->totals($lines, (float) ($data['discount_total'] ?? 0));
            DB::table('quotations')->insert([
                'id' => $id, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'quotation_number' => $this->nextNumber($tenant->id, $outlet->id, $now),
                'status' => 'draft', 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now,
            ] + $this->header($tenant->id, $data) + $totals);
            $this->insertLines($tenant->id, $id, $lines, $now);
            $this->audit($tenant->id, $outlet->id, 'quotation.created', $id, ['total' => $totals['grand_total']], $now);

            return $id;
        });

        return redirect()->route('quotations.show', $id)->with('success', 'Penawaran disimpan sebagai draf.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $this->validated($request);

        DB::transaction(function () use ($tenant, $outlet, $id, $data) {
            $quotation = DB::table('quotations')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('id', $id)->lockForUpdate()->first();
            abort_unless($quotation !== null, 404);
            abort_unless(in_array($quotation->status, self::EDITABLE, true), 422, 'Penawaran ini sudah tidak bisa diubah.');
            $now = now($tenant->timezone);
            $lines = $this->resolveLines($tenant->id, $data['lines']);
            $totals = $this->totals($lines, (float) ($data['discount_total'] ?? 0));
            DB::table('quotations')->where('id', $id)->update($this->header($tenant->id, $data) + $totals + ['updated_at' => $now]);
            DB::table('quotation_items')->where('tenant_id', $tenant->id)->where('quotation_id', $id)->delete();
            $this->insertLines($tenant->id, $id, $lines, $now);
            $this->audit($tenant->id, $outlet->id, 'quotation.updated', $id, ['total' => $totals['grand_total']], $now);
        });

        return redirect()->route('quotations.show', $id)->with('success', 'Penawaran diperbarui.');
    }

    public function show(Request $request, string $id): View
    {
        $tenant = $request->attributes->get('tenant');
        $quotation = $this->findOrFail($request, $id);
        $quotation->is_expired = self::isExpired($quotation, $tenant);
        $items = DB::table('quotation_items')->where('tenant_id', $tenant->id)->where('quotation_id', $id)->orderBy('created_at')->orderBy('name_snapshot')->get();
        $sale = $quotation->converted_sale_id ? DB::table('sales')->where('tenant_id', $tenant->id)->where('id', $quotation->converted_sale_id)->first(['id', 'sale_number']) : null;
        $customers = $quotation->customer_id ? collect() : DB::table('customers')->where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('name')->get(['id', 'name']);

        return view('quotations.show', ['quotation' => $quotation, 'items' => $items, 'sale' => $sale, 'customers' => $customers, 'transitions' => self::TRANSITIONS[$quotation->status] ?? []]);
    }

    public function print(Request $request, string $id): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $quotation = $this->findOrFail($request, $id);
        abort_if($quotation->status === 'cancelled', 422, 'Penawaran yang dibatalkan tidak bisa dicetak.');
        $items = DB::table('quotation_items')->where('tenant_id', $tenant->id)->where('quotation_id', $id)->orderBy('created_at')->orderBy('name_snapshot')->get();

        return view('documents.quotation', [
            'tenant' => $tenant, 'outlet' => $outlet, 'quotation' => $quotation, 'items' => $items, 'number' => $quotation->quotation_number,
            'words' => Terbilang::rupiah((float) $quotation->grand_total), 'backUrl' => route('quotations.show', $id),
        ]);
    }

    public function transition(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate([
            'status' => ['required', 'in:sent,accepted,rejected,cancelled'],
            'reason' => ['nullable', 'string', 'max:255', 'required_if:status,rejected', 'required_if:status,cancelled'],
        ], ['reason.required_if' => 'Alasan wajib diisi untuk penolakan atau pembatalan.']);

        DB::transaction(function () use ($tenant, $outlet, $id, $data) {
            $quotation = DB::table('quotations')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('id', $id)->lockForUpdate()->first();
            abort_unless($quotation !== null, 404);
            abort_unless(in_array($data['status'], self::TRANSITIONS[$quotation->status] ?? [], true), 422, 'Status penawaran tidak bisa diubah ke tahap itu.');
            $now = now($tenant->timezone);
            DB::table('quotations')->where('id', $id)->update(['status' => $data['status'], 'decision_reason' => $data['reason'] ?? null, 'updated_at' => $now]);
            $this->audit($tenant->id, $outlet->id, 'quotation.'.$data['status'], $id, ['from' => $quotation->status, 'reason' => $data['reason'] ?? null], $now);
        });

        return redirect()->route('quotations.show', $id)->with('success', 'Status penawaran diperbarui.');
    }

    public function extend(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['valid_until' => ['required', 'date', 'after_or_equal:today']]);
        $quotation = $this->findOrFail($request, $id);
        abort_unless(in_array($quotation->status, ['draft', 'sent', 'accepted'], true), 422, 'Masa berlaku penawaran ini tidak bisa diubah.');
        $now = now($tenant->timezone);
        DB::table('quotations')->where('id', $id)->update(['valid_until' => $data['valid_until'], 'updated_at' => $now]);
        $this->audit($tenant->id, $outlet->id, 'quotation.extended', $id, ['valid_until' => $data['valid_until']], $now);

        return redirect()->route('quotations.show', $id)->with('success', 'Masa berlaku diperpanjang.');
    }

    /**
     * Ubah penawaran menjadi penjualan kredit. Harga mengikuti penawaran; promo, poin loyalitas, dan pajak
     * tetap dihitung mesin checkout, jadi total akhir bisa berbeda bila ada promo aktif atau PPN.
     */
    public function convert(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['customer_id' => ['nullable', 'uuid']]);

        $saleId = DB::transaction(function () use ($tenant, $outlet, $id, $data) {
            $quotation = DB::table('quotations')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('id', $id)->lockForUpdate()->first();
            abort_unless($quotation !== null, 404);
            if ($quotation->status === 'converted' && $quotation->converted_sale_id) {
                return $quotation->converted_sale_id;
            }
            abort_unless(in_array($quotation->status, ['draft', 'sent', 'accepted'], true), 422, 'Penawaran ini tidak bisa dikonversi.');
            if (self::isExpired($quotation, $tenant)) {
                throw ValidationException::withMessages(['valid_until' => 'Penawaran sudah melewati masa berlaku. Perpanjang dulu masa berlakunya.']);
            }
            $customerId = $quotation->customer_id ?: ($data['customer_id'] ?? null);
            if (! $customerId) {
                throw ValidationException::withMessages(['customer_id' => 'Pilih pelanggan terdaftar untuk membuat penjualan kredit dari penawaran ini.']);
            }
            abort_unless(DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $customerId)->where('is_active', true)->exists(), 404);

            $items = DB::table('quotation_items')->where('tenant_id', $tenant->id)->where('quotation_id', $id)->orderBy('created_at')->get();
            $checkout = [
                'client_transaction_id' => $quotation->id, 'customer_id' => $customerId,
                'discount' => (float) $quotation->discount_total, 'discount_approved_by' => auth()->id(), 'cash_received' => 0,
                'notes' => 'Dari penawaran '.$quotation->quotation_number,
                'items' => $items->map(fn ($item) => ['variant_id' => $item->product_variant_id, 'unit_id' => null, 'quantity' => (float) $item->quantity, 'unit_price' => (float) $item->unit_price, 'serials' => []])->all(),
                'payments' => [['method' => 'credit', 'amount' => 1]], 'payments_follow_total' => true,
            ];
            $saleId = app(PosController::class)->processCheckout($tenant, $outlet, $checkout, 0.0, null, true);
            $now = now($tenant->timezone);
            DB::table('quotations')->where('id', $id)->update(['status' => 'converted', 'converted_sale_id' => $saleId, 'customer_id' => $customerId, 'updated_at' => $now]);
            $this->audit($tenant->id, $outlet->id, 'quotation.converted', $id, ['sale_id' => $saleId], $now);

            return $saleId;
        });

        return redirect()->route('sales.show', $saleId)->with('success', 'Penawaran dikonversi menjadi penjualan kredit.');
    }

    public static function isExpired(object $quotation, object $tenant): bool
    {
        return in_array($quotation->status, ['draft', 'sent', 'accepted'], true)
            && \Illuminate\Support\Carbon::parse($quotation->valid_until, $tenant->timezone)->endOfDay()->lt(now($tenant->timezone));
    }

    private function form(Request $request, ?object $quotation): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $lines = $quotation ? DB::table('quotation_items')->where('tenant_id', $tenant->id)->where('quotation_id', $quotation->id)->orderBy('created_at')->get() : collect();
        $customers = DB::table('customers')->where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'address', 'phone']);

        return view('quotations.form', ['quotation' => $quotation, 'lines' => $lines, 'customers' => $customers, 'catalog' => $this->catalog($tenant->id, $outlet->id), 'today' => now($tenant->timezone)->format('Y-m-d'), 'validUntilDefault' => now($tenant->timezone)->addDays(14)->format('Y-m-d')]);
    }

    /**
     * @return \Illuminate\Support\Collection<int, object>
     */
    public function catalogFor(string $tenantId, string $outletId)
    {
        return $this->catalog($tenantId, $outletId);
    }

    /**
     * Produk aktif dengan harga eceran satuan dasar (harga outlet menang atas harga umum).
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function catalog(string $tenantId, string $outletId)
    {
        $variants = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->join('units', 'units.id', '=', 'products.base_unit_id')
            ->where('product_variants.tenant_id', $tenantId)->where('product_variants.is_active', true)->where('products.is_active', true)->whereNull('products.deleted_at')
            ->orderBy('products.name')->get(['product_variants.id', 'product_variants.name as variant_name', 'products.name as product_name', 'product_variants.sku', 'products.base_unit_id', 'units.symbol']);
        $prices = DB::table('product_prices')->where('tenant_id', $tenantId)->where('price_type', 'retail')->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('outlet_id')->orWhere('outlet_id', $outletId))
            ->whereIn('product_variant_id', $variants->pluck('id'))->orderByRaw('outlet_id is null')->get(['product_variant_id', 'unit_id', 'price'])
            ->groupBy('product_variant_id');

        return $variants->map(function ($variant) use ($prices) {
            $price = ($prices[$variant->id] ?? collect())->firstWhere('unit_id', $variant->base_unit_id);
            $variant->label = $variant->product_name.($variant->variant_name && $variant->variant_name !== 'Default' ? ' - '.$variant->variant_name : '');
            $variant->price = $price ? (float) $price->price : 0.0;

            return $variant;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'customer_id' => ['nullable', 'uuid'], 'customer_name' => ['nullable', 'string', 'max:160'], 'customer_address' => ['nullable', 'string', 'max:500'], 'customer_phone' => ['nullable', 'string', 'max:40'],
            'quotation_date' => ['required', 'date'], 'valid_until' => ['required', 'date', 'after_or_equal:quotation_date'],
            'discount_total' => ['nullable', 'numeric', 'min:0', 'max:99999999999'], 'notes' => ['nullable', 'string', 'max:2000'], 'terms' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:100'], 'lines.*.variant_id' => ['required', 'uuid'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'], 'lines.*.unit_price' => ['required', 'numeric', 'min:0', 'max:99999999999'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function header(string $tenantId, array $data): array
    {
        $customer = null;
        if (! empty($data['customer_id'])) {
            $customer = DB::table('customers')->where('tenant_id', $tenantId)->where('id', $data['customer_id'])->where('is_active', true)->first();
            abort_unless($customer !== null, 404);
        }

        return [
            'customer_id' => $customer->id ?? null,
            'customer_name' => $customer->name ?? ($data['customer_name'] ?? null),
            'customer_address' => $customer ? $customer->address : ($data['customer_address'] ?? null),
            'customer_phone' => $customer ? $customer->phone : ($data['customer_phone'] ?? null),
            'quotation_date' => $data['quotation_date'], 'valid_until' => $data['valid_until'],
            'notes' => $data['notes'] ?? null, 'terms' => $data['terms'] ?? null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $input
     * @return array<int, array<string, mixed>>
     */
    private function resolveLines(string $tenantId, array $input): array
    {
        $lines = [];
        foreach ($input as $line) {
            $row = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->join('units', 'units.id', '=', 'products.base_unit_id')
                ->where('product_variants.tenant_id', $tenantId)->where('product_variants.id', $line['variant_id'])->where('product_variants.is_active', true)->where('products.is_active', true)->whereNull('products.deleted_at')
                ->first(['product_variants.id', 'product_variants.sku', 'product_variants.name as variant_name', 'products.name as product_name', 'units.symbol']);
            if (! $row) {
                throw ValidationException::withMessages(['lines' => 'Ada produk yang sudah tidak aktif. Hapus baris itu lalu simpan lagi.']);
            }
            $quantity = round((float) $line['quantity'], 4);
            $price = round((float) $line['unit_price'], 2);
            $lines[] = [
                'product_variant_id' => $row->id, 'sku_snapshot' => $row->sku, 'unit_symbol' => $row->symbol, 'quantity' => $quantity, 'unit_price' => $price, 'line_total' => round($quantity * $price, 2),
                'name_snapshot' => $row->product_name.($row->variant_name && $row->variant_name !== 'Default' ? ' - '.$row->variant_name : ''),
            ];
        }

        return $lines;
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<string, float>
     */
    private function totals(array $lines, float $discount): array
    {
        $subtotal = round(array_sum(array_column($lines, 'line_total')), 2);
        $discount = round($discount, 2);
        if ($discount > $subtotal) {
            throw ValidationException::withMessages(['discount_total' => 'Diskon tidak boleh melebihi subtotal.']);
        }

        return ['subtotal' => $subtotal, 'discount_total' => $discount, 'grand_total' => round($subtotal - $discount, 2)];
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function insertLines(string $tenantId, string $quotationId, array $lines, $now): void
    {
        foreach ($lines as $line) {
            DB::table('quotation_items')->insert($line + ['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'quotation_id' => $quotationId, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    private function findOrFail(Request $request, string $id): object
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $quotation = DB::table('quotations')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('id', $id)->first();
        abort_unless($quotation !== null, 404);

        return $quotation;
    }

    private function nextNumber(string $tenantId, string $outletId, $now): string
    {
        $scope = ['tenant_id' => $tenantId, 'outlet_id' => $outletId, 'document_type' => 'quotation', 'period_key' => $now->format('Y')];
        $counter = DB::table('document_counters')->where($scope)->lockForUpdate()->first();
        if (! $counter) {
            DB::table('document_counters')->insertOrIgnore($scope + ['id' => (string) Str::uuid(), 'prefix' => 'QUO', 'next_number' => 1, 'padding' => 5, 'created_at' => $now, 'updated_at' => $now]);
            $counter = DB::table('document_counters')->where($scope)->lockForUpdate()->first();
        }
        DB::table('document_counters')->where('id', $counter->id)->update(['next_number' => $counter->next_number + 1, 'updated_at' => $now]);

        return ($counter->prefix ?: 'QUO').'/'.$scope['period_key'].'/'.str_pad((string) $counter->next_number, $counter->padding, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function audit(string $tenantId, string $outletId, string $action, string $quotationId, array $after, $now): void
    {
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'actor_user_id' => auth()->id(), 'action' => $action,
            'subject_type' => 'quotation', 'subject_id' => $quotationId, 'after' => json_encode($after), 'occurred_at' => $now]);
    }
}
