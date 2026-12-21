<?php

namespace App\Http\Controllers;

use App\Models\AccountingPeriod;
use App\Support\DiscountApproval;
use App\Support\GroupPricing;
use App\Support\LoyaltyEngine;
use App\Support\PromoEngine;
use App\Support\SaleTax;
use App\Support\StockBatches;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PosController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        $tenant = $request->attributes->get('tenant'); $outlet = $request->attributes->get('outlet');
        if (($outlet->location_type ?? 'outlet') === 'warehouse') {
            return redirect()->route('dashboard')->withErrors(['pos' => 'Gudang tidak punya kasir. Pindah ke outlet untuk berjualan.']);
        }
        $relatedSale = null;
        $initialCustomerId = '';
        $initialNotes = '';
        if ($request->filled('add_to_sale')) {
            $relatedSale = DB::table('sales')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)
                ->where('id', $request->input('add_to_sale'))->where('status', 'completed')->first();
            abort_unless($relatedSale, 404);
            $initialCustomerId = $relatedSale->customer_id ?? '';
            $initialNotes = 'Pesanan tambahan dari '.$relatedSale->sale_number;
        }
        $variants = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->join('units', 'units.id', '=', 'products.base_unit_id')
            ->leftJoin('product_categories', 'product_categories.id', '=', 'products.category_id')
            ->where('products.tenant_id', $tenant->id)->where('products.is_active', true)->where('product_variants.is_active', true)
            ->whereNull('products.deleted_at')->select('product_variants.id as variant_id', 'products.id as product_id', 'products.name', 'products.sku',
                'products.product_type', 'products.track_stock', 'products.track_serial', 'products.base_unit_id', 'product_variants.name as variant_name', 'units.symbol as unit_symbol', 'product_categories.name as category_name', 'product_variants.cost_price')->orderBy('products.name')->orderBy('product_variants.created_at')->get();
        $variantIds = $variants->pluck('variant_id')->all();
        $kitVariantIds = $variants->where('product_type', 'kit')->pluck('variant_id')->all();
        $kitComponents = collect();
        if ($kitVariantIds !== []) {
            $kitComponents = DB::table('recipes')->join('recipe_ingredients', 'recipe_ingredients.recipe_id', '=', 'recipes.id')
                ->join('product_variants as component_variants', 'component_variants.id', '=', 'recipe_ingredients.ingredient_variant_id')
                ->join('products as component_products', 'component_products.id', '=', 'component_variants.product_id')
                ->join('units as component_units', 'component_units.id', '=', 'component_products.base_unit_id')
                ->leftJoin('stock_balances as component_stocks', function ($join) use ($tenant, $outlet) {
                    $join->on('component_stocks.product_variant_id', '=', 'component_variants.id')
                        ->where('component_stocks.tenant_id', $tenant->id)->where('component_stocks.outlet_id', $outlet->id);
                })
                ->where('recipes.tenant_id', $tenant->id)->where('recipe_ingredients.tenant_id', $tenant->id)
                ->where('component_products.tenant_id', $tenant->id)->whereIn('recipes.product_variant_id', $kitVariantIds)
                ->orderBy('component_products.name')
                ->get(['recipes.product_variant_id as kit_variant_id', 'recipe_ingredients.quantity', 'component_products.name', 'component_units.symbol as unit_symbol', 'component_stocks.quantity_on_hand'])
                ->map(function ($component) {
                    $component->quantity = (float) $component->quantity;
                    $component->on_hand = (float) ($component->quantity_on_hand ?? 0);

                    return $component;
                })->groupBy('kit_variant_id');
        }
        $now = now($tenant->timezone);
        $prices = DB::table('product_prices')->where('tenant_id', $tenant->id)->whereIn('product_variant_id', $variantIds)
            ->where('price_type', 'retail')->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $now))
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $now))
            ->where(fn ($q) => $q->whereNull('outlet_id')->orWhere('outlet_id', $outlet->id))
            ->get()->sortByDesc(fn ($price) => $price->outlet_id === $outlet->id ? 1 : 0)->groupBy(fn ($price) => $price->product_variant_id.'|'.$price->unit_id)->map->first();
        $stocks = DB::table('stock_balances')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)
            ->whereIn('product_variant_id', $variantIds)->pluck('quantity_on_hand', 'product_variant_id');
        $barcodes = DB::table('product_barcodes')->where('tenant_id', $tenant->id)->whereIn('product_variant_id', $variantIds)
            ->pluck('barcode', 'product_variant_id');
        $conversions = DB::table('product_unit_conversions')->join('units', 'units.id', '=', 'product_unit_conversions.unit_id')->where('product_unit_conversions.tenant_id', $tenant->id)
            ->where('product_unit_conversions.is_sell_unit', true)->get(['product_unit_conversions.product_id', 'product_unit_conversions.unit_id', 'product_unit_conversions.base_quantity', 'units.name as unit_name', 'units.symbol'])->groupBy('product_id');
        $catalog = collect();
        foreach ($variants as $row) {
            $displayName = $row->name.($row->variant_name !== 'Default' ? ' — '.$row->variant_name : '');
            $basePrice = (float) ($prices[$row->variant_id.'|'.$row->base_unit_id]->price ?? 0);
            $stock = (float) ($stocks[$row->variant_id] ?? 0);
            $isKit = $row->product_type === 'kit';
            $kitLines = collect($kitComponents[$row->variant_id] ?? []);
            $kitAvailable = $isKit && $kitLines->isNotEmpty()
                ? (int) floor($kitLines->map(fn ($line) => $line->quantity > 0 ? $line->on_hand / $line->quantity : 0)->min() + 0.00001)
                : 0;
            $kitContents = $kitLines->map(fn ($line) => ['name' => $line->name, 'quantity' => $line->quantity, 'unit_symbol' => $line->unit_symbol])->values()->all();
            $catalog->push((object) [
                'cart_key' => $row->variant_id.':', 'variant_id' => $row->variant_id, 'unit_id' => null, 'factor' => 1, 'product_id' => $row->product_id, 'name' => $displayName,
                'sku' => $row->sku, 'product_type' => $row->product_type, 'is_kit' => $isKit, 'is_menu' => $row->product_type === 'menu',
                'available_quantity' => $isKit ? $kitAvailable : null, 'kit_components' => $kitContents,
                'track_stock' => (bool) $row->track_stock, 'track_serial' => (bool) ($row->track_serial ?? false), 'unit_symbol' => $row->unit_symbol, 'category_name' => $row->category_name,
                'price' => $basePrice, 'stock' => $stock, 'barcode' => $barcodes[$row->variant_id] ?? null,
            ]);
            foreach ($conversions[$row->product_id] ?? [] as $conversion) {
                $unitPrice = (float) ($prices[$row->variant_id.'|'.$conversion->unit_id]->price ?? 0);
                $factor = (float) $conversion->base_quantity;
                $catalog->push((object) [
                    'cart_key' => $row->variant_id.':'.$conversion->unit_id, 'variant_id' => $row->variant_id, 'unit_id' => $conversion->unit_id, 'factor' => $factor, 'product_id' => $row->product_id,
                    'name' => $displayName.' ('.$conversion->unit_name.')', 'sku' => $row->sku, 'product_type' => $row->product_type, 'is_kit' => $isKit, 'is_menu' => $row->product_type === 'menu',
                    'available_quantity' => $isKit ? (int) floor($kitAvailable / max($factor, 0.0001)) : null,
                    'kit_components' => $isKit ? collect($kitContents)->map(fn ($line) => [...$line, 'quantity' => $line['quantity'] * $factor])->all() : [],
                    'track_stock' => (bool) $row->track_stock, 'track_serial' => (bool) ($row->track_serial ?? false), 'unit_symbol' => $conversion->symbol, 'category_name' => $row->category_name,
                    'price' => $unitPrice, 'stock' => floor($stock / $factor * 10000) / 10000, 'barcode' => null,
                ]);
            }
        }
        $catalog = $catalog->filter(fn ($item) => $item->price > 0)->values();
        $customers = DB::table('customers')->where('tenant_id', $tenant->id)->where('is_active', true)->whereNull('deleted_at')->orderBy('name')->get();
        $shift = DB::table('cash_shifts')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)
            ->where('cashier_user_id', auth()->id())->where('status', 'open')->first();

        $xenditEnabled = DB::table('payment_gateway_settings')->where('tenant_id', $tenant->id)->where('provider', 'xendit')->where('is_active', true)->exists();
        $paidCharges = DB::table('payment_gateway_charges')->where('tenant_id', $tenant->id)->where('cashier_user_id', auth()->id())
            ->where('status', 'paid')->whereNull('sale_id')->orderBy('paid_at')->get(['id', 'amount', 'paid_at']);

        return view('pos.index', compact('catalog', 'customers', 'shift', 'xenditEnabled', 'paidCharges', 'relatedSale', 'initialCustomerId', 'initialNotes') + ['taxSettings' => SaleTax::settings($tenant), 'discountApproval' => ['enabled' => DiscountApproval::settings($tenant)['enabled'], 'limitPercent' => DiscountApproval::settings($tenant)['limit_percent'],
            'canApprove' => in_array(request()->attributes->get('role_key'), DiscountApproval::APPROVER_ROLES, true)]]);
    }

    /**
     * Gabungkan item per varian+satuan. Satu varian hanya boleh dijual dalam satu satuan per transaksi
     * agar pengecekan dan pemotongan stok tidak saling menimpa.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array{variant_id: string, unit_id: ?string, quantity: float}>
     */
    public static function normalizeItems(array $items): array
    {
        $grouped = [];
        foreach ($items as $item) {
            $unitId = $item['unit_id'] ?? null;
            $unitId = $unitId === '' ? null : $unitId;
            $variantId = $item['variant_id'];
            if (isset($grouped[$variantId]) && $grouped[$variantId]['unit_id'] !== $unitId) {
                throw ValidationException::withMessages(['items' => 'Satu produk hanya boleh satu satuan per transaksi. Hapus salah satu baris.']);
            }
            $grouped[$variantId] = ['variant_id' => $variantId, 'unit_id' => $unitId, 'quantity' => ($grouped[$variantId]['quantity'] ?? 0) + (float) $item['quantity'],
                'serials' => array_merge($grouped[$variantId]['serials'] ?? [], (array) ($item['serials'] ?? []))];
        }

        return array_values($grouped);
    }

    public function checkout(Request $request): RedirectResponse|JsonResponse
    {
        $tenant = $request->attributes->get('tenant'); $outlet = $request->attributes->get('outlet');
        $data = $request->validate([
            'client_transaction_id' => ['nullable', 'uuid'],
            'offline_sync' => ['nullable', 'boolean'], 'offline_sold_at' => ['nullable', 'date'],
            'customer_id' => ['nullable', 'uuid'], 'discount' => ['nullable', 'numeric', 'min:0'],
            'redeem_points' => ['nullable', 'integer', 'min:0', 'max:100000000'], 'voucher_code' => ['nullable', 'string', 'max:40'], 'approval_pin' => ['nullable', 'string', 'digits_between:4,8'],
            'cash_received' => ['nullable', 'numeric', 'min:0'], 'notes' => ['nullable', 'string', 'max:1000'],
            'payment_proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'items' => ['required', 'array', 'min:1', 'max:100'], 'items.*.variant_id' => ['required', 'uuid'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'], 'items.*.unit_id' => ['nullable', 'uuid'],
            'items.*.serials' => ['nullable', 'array', 'max:999'], 'items.*.serials.*' => ['nullable', 'string', 'max:120'],
            'payments' => ['required', 'array', 'min:1', 'max:4'],
            'payments.*.method' => ['required', 'in:cash,bank_transfer,qris_external,credit'],
            'payments.*.amount' => ['required', 'numeric', 'gt:0'],
        ]);
        $data['items'] = self::normalizeItems($data['items']);
        $data['client_transaction_id'] = $data['client_transaction_id'] ?? (string) Str::uuid();

        // A retry after a lost response must return the first sale without trying
        // to consume stock, cash, or a one-time payment proof again.
        $existingSale = DB::table('sales')->where('tenant_id', $tenant->id)
            ->where('client_transaction_id', $data['client_transaction_id'])->first();
        if ($existingSale) {
            if ($request->expectsJson()) {
                return response()->json(['receipt' => $this->receiptPayload($tenant, $outlet, $existingSale->id)], 200);
            }

            return redirect()->route('sales.show', $existingSale->id)->with('success', 'Transaksi ini sudah berhasil disimpan.');
        }

        if (! empty($data['customer_id'])) abort_unless(DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $data['customer_id'])->where('is_active', true)->exists(), 404);
        if (collect($data['payments'])->contains(fn ($payment) => $payment['method'] === 'credit') && empty($data['customer_id'])) {
            throw ValidationException::withMessages(['customer_id' => 'Pilih pelanggan untuk transaksi kasbon.']);
        }
        $cashApplied = collect($data['payments'])->where('method', 'cash')->sum(fn ($payment) => (float) $payment['amount']);
        if ($cashApplied > 0 && (float) ($data['cash_received'] ?? 0) < $cashApplied) {
            throw ValidationException::withMessages(['cash_received' => 'Uang diterima harus sama atau lebih besar dari pembayaran tunai.']);
        }

        if ($request->hasFile('payment_proof')) {
            $hasManualTransfer = collect($data['payments'])->contains(fn ($payment) => in_array($payment['method'], ['bank_transfer', 'qris_external'], true));
            if (! $hasManualTransfer) {
                throw ValidationException::withMessages(['payment_proof' => 'Lampiran bukti hanya digunakan untuk transfer bank atau QRIS manual.']);
            }
            $extension = $request->file('payment_proof')->extension();
            $data['payment_proof_path'] = $request->file('payment_proof')->storeAs(
                'payment-proofs/'.$tenant->id,
                (string) Str::uuid().'.'.$extension,
                'local',
            );
        }

        try {
            $saleId = $this->processCheckout($tenant, $outlet, $data, $cashApplied);
        } catch (\Throwable $exception) {
            if (! empty($data['payment_proof_path'])) Storage::disk('local')->delete($data['payment_proof_path']);
            throw $exception;
        }

        if ($request->expectsJson()) {
            return response()->json(['receipt' => $this->receiptPayload($tenant, $outlet, $saleId)], 201);
        }

        if ($request->boolean('print_receipt')) {
            return redirect()->route('documents.thermal', ['id' => $saleId, 'auto' => 1]);
        }

        return redirect()->route('sales.show', $saleId)->with('success', 'Transaksi berhasil disimpan.');
    }

    /**
     * Dipakai kasir untuk memastikan sesi masih berlaku dan mengambil token CSRF baru sebelum menyinkronkan antrean offline.
     */
    public function offlineSession(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $shiftOpen = DB::table('cash_shifts')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('cashier_user_id', auth()->id())->where('status', 'open')->exists();

        return response()->json(['csrf_token' => csrf_token(), 'shift_open' => $shiftOpen, 'user_id' => auth()->id(), 'tenant_id' => $tenant->id]);
    }

    public function customerPrices(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['customer_id' => ['nullable', 'uuid']]);
        $pricing = GroupPricing::forCustomer($tenant->id, $data['customer_id'] ?? null);

        return response()->json($pricing ? ['group' => $pricing['name'], 'discount_percent' => $pricing['discount_percent'], 'overrides' => (object) $pricing['overrides']] : ['group' => null, 'discount_percent' => 0, 'overrides' => (object) []]);
    }

    public function promoPreview(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate([
            'items' => ['present', 'array', 'max:100'], 'items.*.variant_id' => ['required', 'uuid'], 'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'items.*.price' => ['required', 'numeric', 'min:0', 'max:99999999999'], 'has_manual_discount' => ['nullable', 'boolean'],
        ]);
        $variants = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->where('products.tenant_id', $tenant->id)
            ->whereIn('product_variants.id', collect($data['items'])->pluck('variant_id')->all())->get(['product_variants.id', 'products.id as product_id', 'products.category_id'])->keyBy('id');
        $lines = [];
        $variantAt = [];
        foreach ($data['items'] as $item) {
            $variant = $variants->get($item['variant_id']);
            if (! $variant) {
                continue;
            }
            $variantAt[count($lines)] = $item['variant_id'];
            $lines[] = ['product_id' => $variant->product_id, 'category_id' => $variant->category_id, 'quantity' => (float) $item['quantity'], 'price' => (float) $item['price']];
        }
        $result = PromoEngine::apply($tenant, $lines, $request->boolean('has_manual_discount'));
        $byVariant = [];
        foreach ($result['lines'] as $index => $line) {
            if ($line['amount'] > 0) {
                $byVariant[$variantAt[$index]] = ['amount' => $line['amount'], 'name' => $line['name']];
            }
        }

        return response()->json(['lines' => (object) $byVariant, 'total' => $result['total'], 'skipped' => $result['skipped']]);
    }

    public function receiptPayload(object $tenant, object $outlet, string $saleId): array
    {
        $sale = DB::table('sales')->where('tenant_id', $tenant->id)->where('id', $saleId)->first();
        abort_unless($sale, 404);
        $customerName = ! empty($sale->customer_id)
            ? DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $sale->customer_id)->value('name')
            : null;
        $items = DB::table('sale_items')->leftJoin('units', 'units.id', '=', 'sale_items.unit_id')
            ->where('sale_items.tenant_id', $tenant->id)->where('sale_items.sale_id', $saleId)->orderBy('sale_items.created_at')
            ->get(['sale_items.name_snapshot', 'sale_items.variant_snapshot', 'sale_items.quantity', 'sale_items.unit_price', 'sale_items.line_subtotal', 'sale_items.line_total', 'sale_items.promo_discount', 'sale_items.promo_name', 'units.symbol as unit_symbol'])
            ->map(fn ($item) => [
                'name' => $item->name_snapshot, 'variant' => $item->variant_snapshot, 'quantity' => (float) $item->quantity,
                'unit' => $item->unit_symbol, 'unit_price' => (float) $item->unit_price,
                'line_subtotal' => (float) $item->line_subtotal, 'line_total' => (float) $item->line_total,
                'promo_discount' => (float) $item->promo_discount, 'promo_name' => $item->promo_name,
            ])->all();
        $receiptPayments = DB::table('payment_allocations')->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->where('payment_allocations.tenant_id', $tenant->id)->where('payment_allocations.sale_id', $saleId)
            ->orderBy('payments.created_at')->get(['payments.method', 'payments.status', 'payment_allocations.amount'])
            ->map(fn ($payment) => ['method' => $payment->method, 'status' => $payment->status, 'amount' => (float) $payment->amount])->all();
        $settings = json_decode((string) $tenant->settings, true) ?: [];

        return [
            'tenant_name' => $tenant->legal_name ?: $tenant->name,
            'outlet_name' => $outlet->name,
            'outlet_address' => $outlet->address,
            'outlet_phone' => $outlet->phone ?: $tenant->phone,
            'sale_number' => $sale->sale_number,
            'sold_at' => now($tenant->timezone)->format('d/m/Y H:i'),
            'cashier' => auth()->user()->name,
            'customer_name' => $customerName,
            'items' => $items,
            'payments' => $receiptPayments,
            'subtotal' => (float) $sale->subtotal,
            'discount' => (float) $sale->discount_total,
            'promo_total' => (float) $sale->promo_total,
            'tax' => (float) $sale->tax_total,
            'tax_mode' => $sale->tax_mode,
            'tax_rate' => (float) $sale->tax_rate,
            'total' => (float) $sale->grand_total,
            'change' => (float) $sale->change_total,
            'credit' => max(0, (float) $sale->grand_total - (float) $sale->paid_total),
            'footer' => $settings['document_footer'] ?? 'Terima kasih',
        ];
    }

    /**
     * Run the whole checkout inside one transaction and return the new sale id.
     *
     * @param  array<string, mixed>  $data
     */
    public function processCheckout(object $tenant, object $outlet, array $data, float $cashApplied, ?string $chargeId = null, bool $allowPriceOverride = false): string
    {
        $data['client_transaction_id'] ??= (string) Str::uuid();
        if (($outlet->location_type ?? 'outlet') === 'warehouse') {
            throw ValidationException::withMessages(['items' => 'Gudang tidak bisa dipakai berjualan. Pindah ke outlet.']);
        }

        try {
            $saleId = DB::transaction(function () use ($data, $tenant, $outlet, $cashApplied, $chargeId, $allowPriceOverride) {
                $existingSaleId = DB::table('sales')->where('tenant_id', $tenant->id)
                    ->where('client_transaction_id', $data['client_transaction_id'])->value('id');
                if ($existingSaleId) return $existingSaleId;

                $shift = DB::table('cash_shifts')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)
                    ->where('cashier_user_id', auth()->id())->where('status', 'open')->lockForUpdate()->first();
                if (! $shift) throw ValidationException::withMessages(['shift' => 'Buka shift sebelum memulai transaksi.']);

                $offline = filter_var($data['offline_sync'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $oversell = ! empty($data['channel_oversell']);
                $soldAt = null;
                if ($offline && ! empty($data['offline_sold_at'])) {
                    $current = now($tenant->timezone);
                    $soldAt = Carbon::parse($data['offline_sold_at'])->setTimezone($tenant->timezone);
                    if ($soldAt->gt($current)) {
                        $soldAt = $current;
                    }
                    if ($soldAt->lt($current->copy()->subDays(7))) {
                        throw ValidationException::withMessages(['offline_sold_at' => 'Transaksi offline lebih dari 7 hari dan tidak bisa disinkronkan otomatis. Catat manual.']);
                    }
                }
                AccountingPeriod::assertOpen($tenant->id, $soldAt ?? now($tenant->timezone));

                // Serialize identical submissions on the cashier's open shift,
                // then recheck after acquiring the lock to close the race window.
                $existingSaleId = DB::table('sales')->where('tenant_id', $tenant->id)
                    ->where('client_transaction_id', $data['client_transaction_id'])->value('id');
                if ($existingSaleId) return $existingSaleId;

                $charge = null;
                if ($chargeId) {
                    $charge = DB::table('payment_gateway_charges')->where('tenant_id', $tenant->id)->where('id', $chargeId)->lockForUpdate()->first();
                    if (! $charge || $charge->status !== 'paid' || $charge->sale_id || $charge->cashier_user_id !== auth()->id()) {
                        throw ValidationException::withMessages(['payments' => 'Pembayaran QRIS tidak valid atau sudah dipakai.']);
                    }
                    $qrisTender = collect($data['payments'])->where('method', 'qris_external')->sum(fn ($payment) => (float) $payment['amount']);
                    if (abs($qrisTender - (float) $charge->amount) > 0.004) {
                        throw ValidationException::withMessages(['payments' => 'Nominal QRIS tidak sama dengan pembayaran yang masuk.']);
                    }
                }

                $groupPricing = GroupPricing::forCustomer($tenant->id, $data['customer_id'] ?? null);
                $lineRows = []; $subtotal = 0.0; $recipeUsage = [];
                foreach ($data['items'] as $item) {
                    $row = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')
                        ->join('units', 'units.id', '=', 'products.base_unit_id')
                        ->where('product_variants.id', $item['variant_id'])->where('product_variants.tenant_id', $tenant->id)
                        ->where('product_variants.is_active', true)->where('products.is_active', true)->whereNull('products.deleted_at')
                        ->select('product_variants.*', 'products.id as product_id', 'products.name as product_name', 'products.sku as product_sku',
                            'products.track_stock', 'products.track_serial', 'products.warranty_months', 'products.category_id', 'products.allow_negative_stock', 'units.id as unit_id', 'units.symbol as unit_symbol')->first();
                    if (! $row) throw ValidationException::withMessages(['items' => 'Ada produk yang sudah tidak aktif. Muat ulang kasir.']);
                    $sellUnitId = $item['unit_id'] ?? $row->unit_id;
                    $factor = 1.0; $unitSymbol = $row->unit_symbol;
                    if ($sellUnitId !== $row->unit_id) {
                        $conversion = DB::table('product_unit_conversions')->join('units', 'units.id', '=', 'product_unit_conversions.unit_id')->where('product_unit_conversions.tenant_id', $tenant->id)
                            ->where('product_unit_conversions.product_id', $row->product_id)->where('product_unit_conversions.unit_id', $sellUnitId)->where('product_unit_conversions.is_sell_unit', true)
                            ->first(['product_unit_conversions.base_quantity', 'units.symbol']);
                        if (! $conversion) throw ValidationException::withMessages(['items' => 'Satuan jual '.$row->product_name.' tidak valid. Muat ulang kasir.']);
                        $factor = (float) $conversion->base_quantity; $unitSymbol = $conversion->symbol;
                    }
                    $pricingDate = now($tenant->timezone);
                    $price = DB::table('product_prices')->where('tenant_id', $tenant->id)->where('product_variant_id', $row->id)->where('unit_id', $sellUnitId)->where('price_type', 'retail')->where('is_active', true)
                        ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $pricingDate))
                        ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $pricingDate))
                        ->where(fn ($q) => $q->whereNull('outlet_id')->orWhere('outlet_id', $outlet->id))
                        ->orderByRaw('outlet_id = ? desc', [$outlet->id])->first();
                    if (! $price) throw ValidationException::withMessages(['items' => 'Harga produk '.$row->product_name.' belum tersedia.']);
                    $balance = DB::table('stock_balances')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)
                        ->where('product_variant_id', $row->id)->lockForUpdate()->first();
                    $soldQuantity = (float) $item['quantity'];
                    $quantity = round($soldQuantity * $factor, 4);
                    if ($row->track_stock && ! $row->allow_negative_stock && ! $offline && ! $oversell && (float) ($balance->quantity_on_hand ?? 0) < $quantity) {
                        throw ValidationException::withMessages(['items' => 'Stok '.$row->product_name.' tidak cukup. Tersedia '.number_format((float) ($balance->quantity_on_hand ?? 0), 2, ',', '.').'.']);
                    }
                    $unitCost = $row->track_stock && $balance ? (float) $balance->average_cost : (float) ($row->cost_price ?? 0);
                    $usage = $row->track_stock ? null : RecipeController::consumption($tenant->id, $outlet->id, $row->id, $quantity);
                    if ($usage) {
                        $unitCost = $quantity > 0 ? round($usage['cost'] / $quantity, 2) : 0.0;
                        foreach ($usage['lines'] as $ingredient) {
                            $recipeUsage[$ingredient['variant_id']] = [
                                'name' => $ingredient['name'], 'allow_negative' => $ingredient['allow_negative'], 'average_cost' => $ingredient['average_cost'],
                                'quantity' => round(($recipeUsage[$ingredient['variant_id']]['quantity'] ?? 0) + $ingredient['quantity'], 4),
                            ];
                        }
                    }
                    if ($allowPriceOverride && ! empty($item['extra_usage'])) {
                        $extraCost = 0.0;
                        foreach ($item['extra_usage'] as $extra) {
                            $ingredient = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->where('product_variants.tenant_id', $tenant->id)
                                ->where('product_variants.id', $extra['variant_id'])->first(['product_variants.id', 'products.name', 'products.allow_negative_stock', 'product_variants.cost_price']);
                            if (! $ingredient) continue;
                            $extraQuantity = round($soldQuantity * (float) $extra['quantity'], 4);
                            $ingredientBalance = DB::table('stock_balances')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('product_variant_id', $ingredient->id)->lockForUpdate()->first();
                            $average = $ingredientBalance && (float) $ingredientBalance->average_cost > 0 ? (float) $ingredientBalance->average_cost : (float) ($ingredient->cost_price ?? 0);
                            $recipeUsage[$ingredient->id] = [
                                'name' => $ingredient->name, 'allow_negative' => (bool) $ingredient->allow_negative_stock, 'average_cost' => $average,
                                'quantity' => round(($recipeUsage[$ingredient->id]['quantity'] ?? 0) + $extraQuantity, 4),
                            ];
                            $extraCost += $extraQuantity * $average;
                        }
                        if ($quantity > 0) $unitCost = round($unitCost + $extraCost / $quantity, 2);
                    }
                    $unitPrice = $allowPriceOverride && array_key_exists('unit_price', $item)
                        ? round((float) $item['unit_price'], 2)
                        : GroupPricing::apply($groupPricing, $row->id, $sellUnitId === $row->unit_id ? null : $sellUnitId, (float) $price->price);
                    $lineTotal = round($soldQuantity * $unitPrice, 2);
                    $subtotal += $lineTotal;
                    $lineNote = $factor != 1.0 ? rtrim(rtrim(number_format($soldQuantity, 4, ',', '.'), '0'), ',').' '.$unitSymbol.' @ Rp '.number_format($unitPrice, 0, ',', '.').' (1 '.$unitSymbol.' = '.rtrim(rtrim(number_format($factor, 4, ',', '.'), '0'), ',').' '.$row->unit_symbol.')' : null;
                    if ($allowPriceOverride && ! empty($item['line_note'])) $lineNote = trim(($lineNote ? $lineNote.' · ' : '').$item['line_note']);
                    $serialIds = $row->track_serial
                        ? SerialController::claimable($tenant->id, $outlet->id, $row->id, (array) ($item['serials'] ?? []), $quantity, $row->product_name)
                        : [];
                    $lineRows[] = ['row' => $row, 'serial_ids' => $serialIds, 'quantity' => $quantity, 'note' => $lineNote, 'price' => $factor != 1.0 ? round($unitPrice / $factor, 2) : $unitPrice,
                        'unit_cost' => $unitCost, 'line_total' => $lineTotal, 'balance' => $balance, 'sold_quantity' => $soldQuantity, 'sold_price' => $unitPrice];
                }
                foreach ($recipeUsage as $ingredientId => $need) {
                    $onHand = (float) DB::table('stock_balances')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('product_variant_id', $ingredientId)->value('quantity_on_hand');
                    if (! $need['allow_negative'] && ! $offline && ! $oversell && $onHand + 0.00001 < $need['quantity']) {
                        throw ValidationException::withMessages(['items' => 'Bahan '.$need['name'].' tidak cukup untuk resep. Tersedia '.number_format($onHand, 2, ',', '.').'.']);
                    }
                }
                $subtotal = round($subtotal, 2);
                $manualDiscount = round((float) ($data['discount'] ?? 0), 2);
                $promoResult = PromoEngine::apply($tenant, array_map(fn ($line) => ['product_id' => $line['row']->product_id, 'category_id' => $line['row']->category_id ?? null,
                    'quantity' => $line['sold_quantity'], 'price' => $line['sold_price']], $lineRows), $manualDiscount > 0);
                $promoTotal = $promoResult['total'];
                if ($manualDiscount > round($subtotal - $promoTotal, 2)) throw ValidationException::withMessages(['discount' => 'Diskon tidak boleh melebihi subtotal setelah promo.']);
                $approvedBy = DiscountApproval::assertApproved($tenant, $data, $manualDiscount, round($subtotal - $promoTotal, 2));
                $loyalty = LoyaltyEngine::quote($tenant, $data['customer_id'] ?? null, round($subtotal - $promoTotal - $manualDiscount, 2), (int) ($data['redeem_points'] ?? 0), $data['voucher_code'] ?? null, true);
                if ($loyalty['errors']) throw ValidationException::withMessages($loyalty['errors']);
                $loyaltyDiscount = round($loyalty['voucher_amount'] + $loyalty['points_amount'], 2);
                $discount = round($manualDiscount + $promoTotal + $loyaltyDiscount, 2);
                $taxSettings = SaleTax::settings($tenant);
                $taxResult = SaleTax::compute($taxSettings, round($subtotal - $discount, 2));
                $taxTotal = $taxResult['tax'];
                $total = $taxResult['total'];
                if (! empty($data['payments_follow_total'])) {
                    if ($total <= 0) throw ValidationException::withMessages(['items' => 'Total transaksi harus lebih dari nol.']);
                    $followMethod = $data['payments'][0]['method'];
                    $data['payments'] = [['method' => $followMethod, 'amount' => $total]];
                    $cashApplied = $followMethod === 'cash' ? $total : 0;
                }
                $tenderTotal = round(collect($data['payments'])->sum(fn ($payment) => (float) $payment['amount']), 2);
                if (abs($tenderTotal - $total) > 0.004) throw ValidationException::withMessages(['payments' => 'Jumlah metode bayar harus sama dengan total transaksi.']);
                $creditAmount = round(collect($data['payments'])->where('method', 'credit')->sum(fn ($payment) => (float) $payment['amount']), 2);
                if ($creditAmount > 0) {
                    $customer = DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $data['customer_id'])->lockForUpdate()->first();
                    if ($customer->credit_limit !== null) {
                        $outstanding = \App\Http\Controllers\CustomerController::outstandingFor($tenant->id, $customer->id);
                        if ($outstanding + $creditAmount > (float) $customer->credit_limit + 0.004) {
                            $room = max(0, (float) $customer->credit_limit - $outstanding);
                            throw ValidationException::withMessages(['customer_id' => 'Melebihi batas kredit '.$customer->name.'. Sisa batas Rp '.number_format($room, 0, ',', '.').'.']);
                        }
                    }
                }
                $cashReceived = round((float) ($data['cash_received'] ?? 0), 2);
                if ($cashApplied > 0 && $cashReceived < $cashApplied) throw ValidationException::withMessages(['cash_received' => 'Uang tunai belum cukup.']);

                $saleNumber = $this->nextNumber($tenant->id, $outlet->id, 'sale');
                $saleId = (string) Str::uuid(); $now = $soldAt ?? now($tenant->timezone);
                if ($offline) {
                    DB::table('audit_logs')->insert([
                        'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'actor_user_id' => auth()->id(), 'action' => 'sale.offline_synced',
                        'subject_type' => 'sale', 'subject_id' => $saleId, 'after' => json_encode(['client_transaction_id' => $data['client_transaction_id'], 'sold_at' => $now->toIso8601String(), 'synced_at' => now()->toIso8601String()]),
                        'ip_address' => request()->ip(), 'occurred_at' => now(),
                    ]);
                }
                $paidTotal = collect($data['payments'])->reject(fn ($payment) => $payment['method'] === 'credit')->sum(fn ($payment) => (float) $payment['amount']);
                DB::table('sales')->insert([
                    'id' => $saleId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'cash_shift_id' => $shift->id,
                    'customer_id' => $data['customer_id'] ?? null, 'cashier_user_id' => auth()->id(), 'sale_number' => $saleNumber,
                    'client_transaction_id' => $data['client_transaction_id'], 'status' => 'completed', 'channel' => $data['sale_channel'] ?? 'pos', 'sold_at' => $now,
                    'currency' => $tenant->currency, 'subtotal' => $subtotal, 'discount_total' => $discount, 'promo_total' => $promoTotal, 'loyalty_points_redeemed' => $loyalty['points'], 'loyalty_redeem_amount' => $loyalty['points_amount'],
                    'voucher_amount' => $loyalty['voucher_amount'], 'voucher_code' => $loyalty['voucher']->code ?? null, 'discount_approved_by_user_id' => $approvedBy, 'price_group_name' => $groupPricing['name'] ?? null, 'fee_total' => 0,
                    'tax_total' => $taxTotal, 'tax_mode' => $taxTotal > 0 ? $taxSettings['mode'] : null, 'tax_rate' => $taxTotal > 0 ? $taxSettings['rate'] : null, 'grand_total' => $total, 'paid_total' => $paidTotal,
                    'change_total' => max(0, $cashReceived - $cashApplied), 'notes' => $data['notes'] ?? null,
                    'completed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
                if ($manualDiscount > 0) DB::table('sale_adjustments')->insert([
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'sale_id' => $saleId, 'type' => 'discount',
                    'label' => 'Diskon transaksi', 'calculation_method' => 'fixed', 'amount' => $manualDiscount, 'created_at' => $now, 'updated_at' => $now,
                ]);
                if ($promoTotal > 0) DB::table('sale_adjustments')->insert([
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'sale_id' => $saleId, 'type' => 'discount',
                    'label' => 'Promo', 'calculation_method' => 'fixed', 'amount' => $promoTotal, 'created_at' => $now, 'updated_at' => $now,
                ]);

                if ($approvedBy) DB::table('audit_logs')->insert([
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'actor_user_id' => auth()->id(), 'action' => 'discount.approved', 'subject_type' => 'sale', 'subject_id' => $saleId,
                    'after' => json_encode(['approved_by' => $approvedBy, 'manual_discount' => $manualDiscount]), 'occurred_at' => $now,
                ]);
                if ($loyalty['voucher_amount'] > 0) DB::table('sale_adjustments')->insert([
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'sale_id' => $saleId, 'type' => 'discount',
                    'label' => 'Voucher '.$loyalty['voucher']->code, 'calculation_method' => 'fixed', 'amount' => $loyalty['voucher_amount'], 'created_at' => $now, 'updated_at' => $now,
                ]);
                if ($loyalty['points_amount'] > 0) DB::table('sale_adjustments')->insert([
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'sale_id' => $saleId, 'type' => 'discount',
                    'label' => 'Tukar poin ('.$loyalty['points'].')', 'calculation_method' => 'fixed', 'amount' => $loyalty['points_amount'], 'created_at' => $now, 'updated_at' => $now,
                ]);
                if ($loyalty['points'] > 0) LoyaltyEngine::redeem($tenant, $data['customer_id'], $saleId, $loyalty['points'], $now);
                if ($loyalty['voucher']) LoyaltyEngine::recordVoucher($tenant, $loyalty['voucher'], $saleId, $data['customer_id'] ?? null, $loyalty['voucher_amount'], $now);
                if (! empty($data['customer_id'])) {
                    $earned = LoyaltyEngine::earn($tenant, $data['customer_id'], $saleId, round($subtotal - $discount, 2), $total > 0 ? $paidTotal / $total : 0, $now);
                    if ($earned > 0) DB::table('sales')->where('id', $saleId)->update(['loyalty_points_earned' => $earned]);
                }

                if ($charge) {
                    DB::table('payment_gateway_charges')->where('id', $charge->id)->update(['status' => 'used', 'sale_id' => $saleId, 'updated_at' => $now]);
                }

                $cogs = 0.0;
                $netByLine = [];
                $lineDiscounts = [];
                $manualCursor = 0.0;
                $manualBase = max($subtotal - $promoTotal, 0.01);
                $allocDiscount = round($manualDiscount + $loyaltyDiscount, 2);
                foreach ($lineRows as $netIndex => $netLine) {
                    $linePromo = $promoResult['lines'][$netIndex]['amount'];
                    $manualShare = $netIndex === count($lineRows) - 1 ? round($allocDiscount - $manualCursor, 2) : round($allocDiscount * ($netLine['line_total'] - $linePromo) / $manualBase, 2);
                    $manualCursor += $manualShare;
                    $lineDiscounts[$netIndex] = round($linePromo + $manualShare, 2);
                    $netByLine[$netIndex] = round($netLine['line_total'] - $lineDiscounts[$netIndex], 2);
                }
                $taxByLine = $taxTotal > 0 ? SaleTax::allocate($taxTotal, $netByLine) : array_fill(0, count($lineRows), 0.0);
                $lastLineIndex = count($lineRows) - 1;
                foreach ($lineRows as $lineIndex => $line) {
                    $row = $line['row']; $qty = $line['quantity']; $cost = $line['unit_cost'];
                    $lineDiscount = $lineDiscounts[$lineIndex];
                    $netLineTotal = round($line['line_total'] - $lineDiscount, 2);
                    $saleItemId = (string) Str::uuid();
                    DB::table('sale_items')->insert([
                        'id' => $saleItemId, 'tenant_id' => $tenant->id, 'sale_id' => $saleId,
                        'product_id' => $row->product_id, 'product_variant_id' => $row->id, 'unit_id' => $row->unit_id,
                        'sku_snapshot' => $row->product_sku, 'name_snapshot' => $row->product_name, 'variant_snapshot' => $row->name,
                        'quantity' => $qty, 'base_quantity' => $qty, 'unit_price' => $line['price'], 'discount_amount' => $lineDiscount,
                        'promo_discount' => $promoResult['lines'][$lineIndex]['amount'], 'promo_id' => $promoResult['lines'][$lineIndex]['promo_id'], 'promo_name' => $promoResult['lines'][$lineIndex]['name'],
                        'tax_amount' => $taxByLine[$lineIndex], 'unit_cost_snapshot' => $cost, 'line_subtotal' => $line['line_total'], 'note' => $line['note'] ?? null,
                        'line_total' => $taxSettings['mode'] === 'inclusive' ? round($netLineTotal - $taxByLine[$lineIndex], 2) : $netLineTotal, 'line_type' => 'product', 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    if ($line['serial_ids']) {
                        SerialController::markSold($tenant->id, $line['serial_ids'], $saleId, $saleItemId, $data['customer_id'] ?? null, $now, (int) $row->warranty_months);
                    }
                    if ($row->track_stock) {
                        $balance = $line['balance'];
                        $newQuantity = (float) ($balance->quantity_on_hand ?? 0) - $qty;
                        $valueDelta = round($cost * $qty, 2);
                        DB::table('stock_movements')->insert([
                            'id' => $saleMovementId = (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id,
                            'product_variant_id' => $row->id, 'occurred_at' => $now, 'movement_type' => 'sale',
                            'quantity_delta' => -$qty, 'unit_cost' => $cost, 'value_delta' => -$valueDelta,
                            'source_type' => 'sale', 'source_id' => $saleId, 'source_line_id' => $saleItemId,
                            'idempotency_key' => 'sale:'.$saleId.':'.$row->id, 'created_by_user_id' => auth()->id(),
                            'device_id' => null, 'created_at' => $now, 'updated_at' => $now,
                        ]);
                        DB::table('stock_balances')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)
                            ->where('product_variant_id', $row->id)->update([
                                'quantity_on_hand' => $newQuantity, 'inventory_value' => round((float) ($balance->inventory_value ?? 0) - $valueDelta, 2),
                                'version' => (int) ($balance->version ?? 0) + 1, 'updated_at' => $now,
                            ]);
                        StockBatches::consumeIfTracked($tenant->id, $outlet->id, $row->id, $qty, $saleMovementId, StockBatches::allowExpiredSale($tenant), $now, $row->product_name);
                        $cogs += $valueDelta;
                    }
                }

                foreach ($recipeUsage as $ingredientId => $need) {
                    $balance = DB::table('stock_balances')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('product_variant_id', $ingredientId)->lockForUpdate()->first();
                    $valueDelta = round($need['average_cost'] * $need['quantity'], 2);
                    DB::table('stock_movements')->insert([
                        'id' => $usageMovementId = (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'product_variant_id' => $ingredientId, 'occurred_at' => $now,
                        'movement_type' => 'recipe_usage', 'quantity_delta' => -$need['quantity'], 'unit_cost' => $need['average_cost'], 'value_delta' => -$valueDelta,
                        'source_type' => 'sale', 'source_id' => $saleId, 'idempotency_key' => 'sale-recipe:'.$saleId.':'.$ingredientId,
                        'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    if ($balance) {
                        DB::table('stock_balances')->where('id', $balance->id)->update([
                            'quantity_on_hand' => (float) $balance->quantity_on_hand - $need['quantity'], 'inventory_value' => round((float) $balance->inventory_value - $valueDelta, 2),
                            'version' => (int) $balance->version + 1, 'updated_at' => $now,
                        ]);
                    } else {
                        DB::table('stock_balances')->insert([
                            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'product_variant_id' => $ingredientId, 'quantity_on_hand' => -$need['quantity'],
                            'inventory_value' => -$valueDelta, 'average_cost' => $need['average_cost'], 'version' => 1, 'created_at' => $now, 'updated_at' => $now,
                        ]);
                    }
                    StockBatches::consumeIfTracked($tenant->id, $outlet->id, $ingredientId, $need['quantity'], $usageMovementId, StockBatches::allowExpiredSale($tenant), $now, $need['name']);
                    $cogs += $valueDelta;
                }

                $debits = [];
                $payments = [];
                foreach ($data['payments'] as $i => $tender) {
                    $method = $tender['method']; $amount = round((float) $tender['amount'], 2);
                    $cashAccount = $method === 'credit' ? null : DB::table('cash_accounts')->where('tenant_id', $tenant->id)
                        ->where('outlet_id', $outlet->id)->where('type', match ($method) {
                            'cash' => 'cash', 'bank_transfer' => 'bank', 'qris_external' => 'qris_clearing',
                        })->where('is_active', true)->first();
                    if ($method !== 'credit' && ! $cashAccount) throw ValidationException::withMessages(['payments' => 'Akun metode bayar belum disiapkan.']);
                    $paymentId = (string) Str::uuid();
                    DB::table('payments')->insert([
                        'id' => $paymentId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'cash_shift_id' => $shift->id,
                        'customer_id' => $data['customer_id'] ?? null, 'cash_account_id' => $cashAccount->id ?? null,
                        'confirmed_by_user_id' => $method === 'credit' ? null : auth()->id(),
                        'payment_number' => 'PAY-'.$saleNumber.'-'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT),
                        'method' => $method, 'status' => $method === 'credit' ? 'pending' : 'confirmed', 'amount' => $amount,
                        'received_at' => $method === 'credit' ? null : $now, 'confirmed_at' => $method === 'credit' ? null : $now,
                        'idempotency_key' => 'checkout:'.$saleId.':'.$i, 'created_at' => $now, 'updated_at' => $now,
                        'metadata' => ! empty($data['payment_proof_path']) && in_array($method, ['bank_transfer', 'qris_external'], true)
                            ? json_encode(['proof_path' => $data['payment_proof_path']]) : null,
                    ]);
                    DB::table('payment_allocations')->insert([
                        'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'payment_id' => $paymentId,
                        'sale_id' => $saleId, 'amount' => $amount, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    if ($method === 'credit') {
                        $receivable = DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', '1200')->first();
                        $debits[$receivable->id] = ($debits[$receivable->id] ?? 0) + $amount;
                    } else {
                        $debits[$cashAccount->chart_account_id] = ($debits[$cashAccount->chart_account_id] ?? 0) + $amount;
                    }
                }

                $entryId = (string) Str::uuid();
                $entryNumber = 'JRN-'.$saleNumber;
                DB::table('journal_entries')->insert([
                    'id' => $entryId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id,
                    'entry_number' => $entryNumber, 'entry_date' => $now->toDateString(), 'status' => 'posted',
                    'description' => 'Penjualan '.$saleNumber, 'source_type' => 'sale', 'source_id' => $saleId,
                    'idempotency_key' => 'sale:'.$saleId.':journal', 'posted_at' => $now, 'posted_by_user_id' => auth()->id(),
                    'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now,
                ]);
                foreach ($debits as $accountId => $amount) $this->journalLine($tenant->id, $entryId, $accountId, $amount, 0, 'Penerimaan '.$saleNumber, $now);
                $salesAccount = DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', '4010')->first();
                $this->journalLine($tenant->id, $entryId, $salesAccount->id, 0, round($total - $taxTotal, 2), 'Penjualan '.$saleNumber, $now);
                if ($taxTotal > 0) $this->journalLine($tenant->id, $entryId, SaleTax::account($tenant->id)->id, 0, $taxTotal, 'PPN '.$saleNumber, $now);
                if ($cogs > 0) {
                    $cogsAccount = DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', '5010')->first();
                    $inventoryAccount = DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', '1100')->first();
                    $this->journalLine($tenant->id, $entryId, $cogsAccount->id, $cogs, 0, 'HPP '.$saleNumber, $now);
                    $this->journalLine($tenant->id, $entryId, $inventoryAccount->id, 0, $cogs, 'Persediaan '.$saleNumber, $now);
                }

                DB::table('audit_logs')->insert([
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id,
                    'actor_user_id' => auth()->id(), 'action' => 'sale.completed', 'subject_type' => 'sale',
                    'subject_id' => $saleId, 'after' => json_encode(['sale_number' => $saleNumber, 'total' => $total]),
                    'occurred_at' => $now,
                ]);

                DB::table('outbox_messages')->insert([
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'aggregate_type' => 'sale', 'aggregate_id' => $saleId,
                    'event_type' => 'sale.completed', 'payload' => json_encode(['sale_id' => $saleId, 'sale_number' => $saleNumber]),
                    'occurred_at' => $now, 'attempts' => 0, 'created_at' => $now,
                ]);

                return $saleId;
            }, attempts: 3);
        } catch (QueryException $exception) {
            // A parallel retry can pass both reads before either request inserts.
            // The unique index is the final arbiter; return its committed sale.
            $existingSaleId = DB::table('sales')->where('tenant_id', $tenant->id)
                ->where('client_transaction_id', $data['client_transaction_id'])->value('id');
            if ($existingSaleId) return $existingSaleId;

            report($exception);
            throw $exception;
        }

        return $saleId;
    }

    private function nextNumber(string $tenantId, string $outletId, string $type): string
    {
        $period = now()->format('Y');
        $scope = ['tenant_id' => $tenantId, 'outlet_id' => $outletId, 'document_type' => $type, 'period_key' => $period];
        $counter = DB::table('document_counters')->where($scope)->lockForUpdate()->first();
        if (! $counter) {
            $previous = DB::table('document_counters')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)
                ->where('document_type', $type)->orderByDesc('period_key')->first();
            DB::table('document_counters')->insertOrIgnore($scope + [
                'id' => (string) Str::uuid(), 'prefix' => $previous->prefix ?? strtoupper(substr($type, 0, 3)),
                'next_number' => 1, 'padding' => $previous->padding ?? 5, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $counter = DB::table('document_counters')->where($scope)->lockForUpdate()->first();
        }
        DB::table('document_counters')->where('id', $counter->id)->update(['next_number' => $counter->next_number + 1, 'updated_at' => now()]);
        return ($counter->prefix ?: strtoupper(substr($type, 0, 3))).'/'.$period.'/'.str_pad((string) $counter->next_number, $counter->padding, '0', STR_PAD_LEFT);
    }

    private function journalLine(string $tenantId, string $entryId, string $accountId, float $debit, float $credit, string $description, $now): void
    {
        DB::table('journal_lines')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'journal_entry_id' => $entryId,
            'account_id' => $accountId, 'description' => $description, 'debit' => round($debit, 2),
            'credit' => round($credit, 2), 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
}
