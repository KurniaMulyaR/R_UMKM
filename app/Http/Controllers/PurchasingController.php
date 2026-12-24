<?php

namespace App\Http\Controllers;

use App\Models\AccountingPeriod;
use App\Support\AssetRegistry;
use App\Support\PublicCatalog;
use App\Support\StockBatches;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Support\CsvDownload;
use Throwable;

class PurchasingController extends Controller
{
    public function suppliers(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $showDeleted = $request->boolean('show_deleted');
        $query = DB::table('suppliers')->leftJoin('supplier_bills', function ($join) {
            $join->on('supplier_bills.supplier_id', '=', 'suppliers.id')->whereIn('supplier_bills.status', ['open', 'partial']);
        })->where('suppliers.tenant_id', $tenant->id);
        $showDeleted ? $query->whereNotNull('suppliers.deleted_at') : $query->whereNull('suppliers.deleted_at');
        $suppliers = $query->groupBy('suppliers.id', 'suppliers.name', 'suppliers.contact_name', 'suppliers.phone', 'suppliers.payment_terms_days', 'suppliers.is_active', 'suppliers.deleted_at')->orderBy('suppliers.name')->select('suppliers.id', 'suppliers.name', 'suppliers.contact_name', 'suppliers.phone', 'suppliers.email', 'suppliers.address', 'suppliers.notes', 'suppliers.payment_terms_days', 'suppliers.is_active', 'suppliers.deleted_at', DB::raw('COALESCE(SUM(supplier_bills.balance_due), 0) as payable'))->paginate(20);
        $deletedCount = DB::table('suppliers')->where('tenant_id', $tenant->id)->whereNotNull('deleted_at')->count();

        return view('purchasing.suppliers', compact('suppliers', 'showDeleted', 'deletedCount'));
    }

    public function storeSupplier(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['name' => ['required', 'string', 'max:160'], 'contact_name' => ['nullable', 'string', 'max:160'],            'phone' => ['nullable', 'string', 'max:32'], 'email' => ['nullable', 'email', 'max:190'],            'address' => ['nullable', 'string', 'max:1000'], 'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365']]);
        DB::table('suppliers')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $data['name'],            'contact_name' => $data['contact_name'] ?? null, 'phone' => $data['phone'] ?? null, 'email' => $data['email'] ?? null,            'address' => $data['address'] ?? null, 'payment_terms_days' => $data['payment_terms_days'] ?? null,            'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('success', 'Supplier berhasil ditambahkan.');
    }

    public function updateSupplier(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['name' => ['required', 'string', 'max:160'], 'contact_name' => ['nullable', 'string', 'max:160'],            'phone' => ['nullable', 'string', 'max:32'], 'email' => ['nullable', 'email', 'max:190'],            'address' => ['nullable', 'string', 'max:1000'], 'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],            'notes' => ['nullable', 'string', 'max:2000']]);
        $exists = DB::table('suppliers')->where('tenant_id', $tenant->id)->where('id', $id)->whereNull('deleted_at')->exists();
        abort_unless($exists, 404);
        DB::table('suppliers')->where('tenant_id', $tenant->id)->where('id', $id)->whereNull('deleted_at')->update(['name' => $data['name'], 'contact_name' => $data['contact_name'] ?? null, 'phone' => $data['phone'] ?? null,            'email' => $data['email'] ?? null, 'address' => $data['address'] ?? null,            'payment_terms_days' => $data['payment_terms_days'] ?? null, 'notes' => $data['notes'] ?? null, 'updated_at' => now()]);

        return back()->with('success', 'Data supplier berhasil diperbarui.');
    }

    public function toggleSupplierStatus(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $supplier = DB::table('suppliers')->where('tenant_id', $tenant->id)->where('id', $id)->whereNull('deleted_at')->first();
        abort_unless($supplier !== null, 404);
        $active = ! (bool) $supplier->is_active;
        DB::table('suppliers')->where('tenant_id', $tenant->id)->where('id', $id)->update(['is_active' => $active, 'updated_at' => now()]);

        return back()->with('success', $active ? 'Supplier diaktifkan.' : 'Supplier dinonaktifkan.');
    }

    public function deleteSupplier(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $deleted = DB::table('suppliers')->where('tenant_id', $tenant->id)->where('id', $id)->whereNull('deleted_at')->update(['is_active' => false, 'deleted_at' => now(), 'updated_at' => now()]);
        abort_unless($deleted > 0, 404);

        return back()->with('success', 'Supplier dihapus dari daftar aktif. Riwayat pembelian dan hutang tetap tersimpan.');
    }

    public function restoreSupplier(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $restored = DB::table('suppliers')->where('tenant_id', $tenant->id)->where('id', $id)->whereNotNull('deleted_at')->update(['is_active' => false, 'deleted_at' => null, 'updated_at' => now()]);
        abort_unless($restored > 0, 404);

        return back()->with('success', 'Supplier dipulihkan dalam status nonaktif.');
    }

    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $orders = DB::table('purchase_orders')->join('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')->where('purchase_orders.tenant_id', $tenant->id)->where('purchase_orders.outlet_id', $outlet->id)->orderByDesc('purchase_orders.created_at')->select('purchase_orders.*', 'suppliers.name as supplier_name')->paginate(15);
        $payable = (float) DB::table('supplier_bills')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->whereIn('status', ['open', 'partial'])->sum('balance_due');

        return view('purchasing.orders', compact('orders', 'payable'));
    }

    public function aging(Request $request): View|StreamedResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $today = Carbon::now($tenant->timezone)->startOfDay();
        $bills = DB::table('supplier_bills')->join('suppliers', 'suppliers.id', '=', 'supplier_bills.supplier_id')->where('supplier_bills.tenant_id', $tenant->id)->where('supplier_bills.outlet_id', $outlet->id)->whereIn('supplier_bills.status', ['open', 'partial'])->where('supplier_bills.balance_due', '>', 0)->orderBy('supplier_bills.due_at')->get(['supplier_bills.*', 'suppliers.name as supplier_name']);
        $buckets = ['current' => 'Belum jatuh tempo', 'd30' => '1–30 hari', 'd60' => '31–60 hari', 'd90' => '61–90 hari', 'over' => '> 90 hari'];
        $bucketOf = function (int $daysLate): string {
            return match (true) {
                $daysLate <= 0 => 'current',
                $daysLate <= 30 => 'd30',
                $daysLate <= 60 => 'd60',
                $daysLate <= 90 => 'd90',
                default => 'over',
            };
        };
        $suppliers = [];
        $totals = array_fill_keys(array_keys($buckets), 0.0);
        foreach ($bills as $bill) {
            $due = $bill->due_at ? Carbon::parse($bill->due_at)->startOfDay() : $today;
            $daysLate = $due->lt($today) ? (int) $due->diffInDays($today) : 0;
            $bill->days_late = $daysLate;
            $key = $bucketOf($daysLate);
            $row = $suppliers[$bill->supplier_id] ?? ['name' => $bill->supplier_name, 'buckets' => array_fill_keys(array_keys($buckets), 0.0), 'total' => 0.0];
            $row['buckets'][$key] += (float) $bill->balance_due;
            $row['total'] += (float) $bill->balance_due;
            $suppliers[$bill->supplier_id] = $row;
            $totals[$key] += (float) $bill->balance_due;
        }
        uasort($suppliers, fn ($a, $b) => $b['total'] <=> $a['total']);

        if ($request->query('format') === 'csv') {
            $lines = array_map(fn ($row) => array_merge([$row['name']], array_values(array_map(fn ($value) => round($value, 2), $row['buckets'])), [round($row['total'], 2)]), array_values($suppliers));
            $lines[] = array_merge(['TOTAL'], array_values(array_map(fn ($value) => round($value, 2), $totals)), [round(array_sum($totals), 2)]);

            return CsvDownload::stream('umur-utang-'.$today->toDateString().'.csv', array_merge(['pemasok'], array_values($buckets), ['total']), $lines);
        }

        return view('purchasing.aging', ['buckets' => $buckets, 'suppliers' => $suppliers, 'totals' => $totals, 'bills' => $bills, 'grandTotal' => array_sum($totals)]);
    }

    public function create(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $suppliers = DB::table('suppliers')->where('tenant_id', $tenant->id)->where('is_active', true)->whereNull('deleted_at')->orderBy('name')->get();
        $variants = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->join('units', 'units.id', '=', 'products.base_unit_id')
            ->where('products.tenant_id', $tenant->id)->where('products.track_stock', true)->whereNull('products.deleted_at')->orderBy('products.name')
            ->get(['product_variants.id', 'products.name as product_name', 'products.sku as product_sku', 'product_variants.name as variant_name', 'product_variants.sku as variant_sku', 'product_variants.cost_price', 'units.precision']);
        $repeatSource = null;
        $initialItems = [];
        $sourceId = (string) $request->query('repeat_from', '');
        if ($sourceId !== '') {
            $repeatSource = DB::table('purchase_orders')->where('tenant_id', $tenant->id)->where('outlet_id', $request->attributes->get('outlet')->id)->where('id', $sourceId)->first();
            abort_unless($repeatSource, 404);
            if (! $suppliers->contains('id', $repeatSource->supplier_id)) {
                $sourceSupplier = DB::table('suppliers')->where('tenant_id', $tenant->id)->where('id', $repeatSource->supplier_id)->first();
                if ($sourceSupplier) {
                    $suppliers->push($sourceSupplier);
                }
            }
            $initialItems = DB::table('purchase_order_items')->join('units', 'units.id', '=', 'purchase_order_items.unit_id')->where('purchase_order_id', $repeatSource->id)->orderBy('purchase_order_items.created_at')->get()
                ->map(fn ($item) => ['variant_id' => $item->product_variant_id, 'quantity' => round((float) $item->ordered_quantity, (int) $item->precision), 'unit_cost' => (float) $item->unit_cost, 'precision' => (int) $item->precision])->values()->all();
            $missingVariantIds = collect($initialItems)->pluck('variant_id')->diff($variants->pluck('id'))->values();
            if ($missingVariantIds->isNotEmpty()) {
                $historicalVariants = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->join('units', 'units.id', '=', 'products.base_unit_id')
                    ->where('products.tenant_id', $tenant->id)->whereIn('product_variants.id', $missingVariantIds)->orderBy('products.name')
                    ->get(['product_variants.id', 'products.name as product_name', 'products.sku as product_sku', 'product_variants.name as variant_name', 'product_variants.sku as variant_sku', 'product_variants.cost_price', 'units.precision']);
                $variants = $variants->concat($historicalVariants)->values();
            }
        }
        $variantOptions = $variants->map(fn ($variant) => [
            'id' => $variant->id,
            'label' => $variant->product_name.($variant->variant_name && $variant->variant_name !== 'Default' ? ' — '.$variant->variant_name : '').' · '.($variant->variant_sku ?: $variant->product_sku),
            'cost' => (float) $variant->cost_price,
            'precision' => (int) $variant->precision,
        ])->values()->all();

        $supplierCosts = \App\Support\SupplierPrices::lastCostMap($tenant->id);

        return view('purchasing.create', compact('suppliers', 'variantOptions', 'repeatSource', 'initialItems', 'supplierCosts'));
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['supplier_id' => ['required', 'uuid'], 'needed_at' => ['nullable', 'date'],            'items' => ['required', 'array', 'min:1', 'max:100'], 'items.*.variant_id' => ['required_without:items.*.asset', 'nullable', 'uuid'], 'items.*.asset' => ['nullable', 'boolean'], 'items.*.name' => ['required_with:items.*.asset', 'nullable', 'string', 'max:160'],
            'items.*.asset_category' => ['nullable', 'in:'.implode(',', array_keys(AssetController::CATEGORIES))], 'items.*.useful_life_months' => ['nullable', 'integer', 'min:1', 'max:600'],            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'],            'items.*.unit_cost' => ['required', 'numeric', 'min:0', 'max:99999999999']]);
        abort_unless(DB::table('suppliers')->where('tenant_id', $tenant->id)->where('id', $data['supplier_id'])->exists(), 404);
        $orderId = $this->createDraftOrder($tenant, $outlet, $data);

        return redirect()->route('purchasing.show', $orderId)->with('success', 'Pesanan beli disimpan sebagai draf.');
    }

    /**
     * Simpan satu pesanan beli berstatus draf. Dipakai form PO dan draf PO dari rekomendasi restock.
     *
     * @param  array{supplier_id: string, needed_at?: ?string, items: list<array{variant_id: string, quantity: float|int|string, unit_cost: float|int|string}>}  $data
     */
    public function createDraftOrder(object $tenant, object $outlet, array $data): string
    {
        abort_unless(DB::table('suppliers')->where('tenant_id', $tenant->id)->where('id', $data['supplier_id'])->exists(), 404);

        return DB::transaction(function () use ($tenant, $outlet, $data) {
            $now = now($tenant->timezone);
            $orderId = (string) Str::uuid();
            $lines = [];
            $subtotal = 0.0;
            foreach ($data['items'] as $row) {
                if (! empty($row['asset'])) {
                    $quantity = (float) $row['quantity'];
                    if ($quantity < 1 || fmod($quantity, 1.0) !== 0.0) {
                        throw ValidationException::withMessages(['items' => 'Jumlah aset harus bilangan bulat.']);
                    }
                    $assetName = trim(strip_tags((string) ($row['name'] ?? '')));
                    if ($assetName === '') {
                        throw ValidationException::withMessages(['items' => 'Aset perlu nama.']);
                    }
                    $lineTotal = round($quantity * (float) $row['unit_cost'], 2);
                    $subtotal += $lineTotal;
                    $lines[] = ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'purchase_order_id' => $orderId, 'product_variant_id' => null, 'sku_snapshot' => null, 'name_snapshot' => $assetName, 'ordered_quantity' => $quantity, 'unit_id' => null,
                        'unit_cost' => $row['unit_cost'], 'received_quantity' => 0, 'line_total' => $lineTotal, 'line_type' => 'asset', 'asset_category' => $row['asset_category'] ?? 'other', 'asset_useful_life_months' => (int) ($row['useful_life_months'] ?? 60),
                        'created_at' => $now, 'updated_at' => $now];

                    continue;
                }
                $variant = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->join('units', 'units.id', '=', 'products.base_unit_id')->where('products.tenant_id', $tenant->id)->where('product_variants.id', $row['variant_id'])->first(['product_variants.id', 'product_variants.sku', 'products.name', 'products.base_unit_id', 'units.precision']);
                if (! $variant) {
                    throw ValidationException::withMessages(['items' => 'Ada produk yang tidak ditemukan di usaha ini.']);
                }
                $precision = (int) $variant->precision;
                $quantity = round((float) $row['quantity'], $precision);
                if (abs((float) $row['quantity'] - $quantity) > 0.0000001) {
                    throw ValidationException::withMessages(['items' => $variant->name.' hanya menerima maksimal '.$precision.' angka desimal sesuai satuannya.']);
                }
                $lineTotal = round($quantity * (float) $row['unit_cost'], 2);
                $subtotal += $lineTotal;
                $lines[] = ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'purchase_order_id' => $orderId,                    'product_variant_id' => $variant->id, 'sku_snapshot' => $variant->sku, 'name_snapshot' => $variant->name,                    'ordered_quantity' => $quantity, 'unit_id' => $variant->base_unit_id, 'unit_cost' => $row['unit_cost'],                    'received_quantity' => 0, 'line_total' => $lineTotal, 'line_type' => 'stock', 'asset_category' => null, 'asset_useful_life_months' => null, 'created_at' => $now, 'updated_at' => $now];
            }            DB::table('purchase_orders')->insert(['id' => $orderId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'supplier_id' => $data['supplier_id'], 'supplier_invoice_number' => $data['supplier_invoice_number'] ?? null, 'supplier_invoice_date' => $data['supplier_invoice_date'] ?? null, 'source' => $data['source'] ?? 'manual',                'po_number' => $this->nextNumber($tenant->id, $outlet->id, 'purchase_order', 'PO', $now),                'status' => 'draft', 'needed_at' => $data['needed_at'] ?? null, 'subtotal' => $subtotal, 'discount_total' => 0,                'total' => $subtotal, 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);
            DB::table('purchase_order_items')->insert($lines);
            $this->audit($tenant->id, $outlet->id, 'purchase_order.created', $orderId, ['total' => $subtotal], $now);

            return $orderId;
        }, attempts: 3);
    }

    /**
     * Buka WhatsApp pemasok dengan pesan pesanan siap kirim (wa.me). Bukan pengiriman otomatis: pengguna menekan kirim sendiri.
     */
    public function whatsapp(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $order = DB::table('purchase_orders')->join('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')->where('purchase_orders.tenant_id', $tenant->id)->where('purchase_orders.outlet_id', $outlet->id)->where('purchase_orders.id', $id)
            ->first(['purchase_orders.*', 'suppliers.name as supplier_name', 'suppliers.phone as supplier_phone']);
        abort_unless($order !== null, 404);
        abort_unless(in_array($order->status, ['ordered', 'partially_received'], true), 422, 'Hanya pesanan yang sudah disetujui yang bisa dikirim ke pemasok.');
        $phone = PublicCatalog::normalizeWhatsapp($order->supplier_phone);
        if ($phone === '') {
            return back()->withErrors(['phone' => 'Pemasok ini belum punya nomor HP. Isi dulu di halaman pemasok.']);
        }
        $items = DB::table('purchase_order_items')->leftJoin('units', 'units.id', '=', 'purchase_order_items.unit_id')->where('purchase_order_items.purchase_order_id', $id)->orderBy('purchase_order_items.created_at')
            ->get(['purchase_order_items.name_snapshot', 'purchase_order_items.ordered_quantity', 'purchase_order_items.unit_cost', 'units.symbol']);
        $number = fn ($value): string => rtrim(rtrim(number_format((float) $value, 4, ',', '.'), '0'), ',');
        $lines = $items->take(40)->map(fn ($item) => '- '.$item->name_snapshot.': '.$number($item->ordered_quantity).' '.($item->symbol ?? '').' @ Rp '.number_format((float) $item->unit_cost, 0, ',', '.'))->all();
        if ($items->count() > 40) {
            $lines[] = '- dan '.($items->count() - 40).' barang lainnya (lihat PO)';
        }
        $text = 'Halo '.$order->supplier_name.', kami '.$tenant->name.' mau memesan (no. '.$order->po_number.'):'."\n".implode("\n", $lines)."\n"
            .'Total perkiraan Rp '.number_format((float) $order->total, 0, ',', '.').'.'.($order->needed_at ? ' Dibutuhkan sebelum '.Carbon::parse($order->needed_at)->format('d/m/Y').'.' : '')
            ."\n".'Mohon konfirmasi ketersediaan dan jadwal kirim. Terima kasih.';
        $now = now($tenant->timezone);
        DB::table('purchase_orders')->where('id', $id)->update(['whatsapp_opened_at' => $now, 'updated_at' => $now]);
        $this->audit($tenant->id, $outlet->id, 'purchase_order.whatsapp_opened', $id, ['supplier_id' => $order->supplier_id], $now);

        return redirect()->away('https://wa.me/'.$phone.'?text='.rawurlencode($text));
    }

    public function show(Request $request, string $id): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $order = DB::table('purchase_orders')->join('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')->where('purchase_orders.tenant_id', $tenant->id)->where('purchase_orders.outlet_id', $outlet->id)->where('purchase_orders.id', $id)->select('purchase_orders.*', 'suppliers.name as supplier_name', 'suppliers.payment_terms_days')->first();
        abort_unless($order !== null, 404);
        $items = DB::table('purchase_order_items')->where('purchase_order_id', $id)->orderBy('created_at')->get();
        if ($request->boolean('modal') && $order->status === 'received') {
            return view('purchasing._completed-order-detail', compact('order', 'items'));
        }
        $bills = DB::table('supplier_bills')->where('tenant_id', $tenant->id)->where('purchase_order_id', $id)->orderBy('billed_at')->get();
        $billPayments = DB::table('payment_allocations')->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->where('payment_allocations.tenant_id', $tenant->id)->whereIn('payment_allocations.supplier_bill_id', $bills->pluck('id'))
            ->orderBy('payments.created_at')->get(['payment_allocations.supplier_bill_id', 'payments.id', 'payments.method', 'payments.amount', 'payments.metadata'])
            ->groupBy('supplier_bill_id');

        $batchTracked = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->leftJoin('product_categories', 'product_categories.id', '=', 'products.category_id')->where('products.tenant_id', $tenant->id)->whereIn('product_variants.id', $items->pluck('product_variant_id')->filter()->all())
            ->get(['product_variants.id', 'products.track_stock', 'products.track_batch', 'product_categories.name as category_name'])
            ->filter(fn ($product) => (bool) $product->track_stock && ((bool) $product->track_batch || StockBatches::categoryRequiresExpiry($product->category_name)))
            ->pluck('id')->all();

        return view('purchasing.show', compact('order', 'items', 'bills', 'batchTracked', 'billPayments'));
    }

    public function approve(Request $request, string $id): RedirectResponse
    {
        $this->approveOrder($request->attributes->get('tenant'), $request->attributes->get('outlet'), $id);

        return back()->with('success', 'Pesanan beli disetujui dan siap diterima barangnya.');
    }

    /** Setujui PO draf. Dipakai tombol setujui dan terima langsung dari nota. */
    public function approveOrder(object $tenant, object $outlet, string $id): void
    {
        $now = now($tenant->timezone);
        $updated = DB::table('purchase_orders')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('id', $id)->where('status', 'draft')->update(['status' => 'ordered', 'ordered_at' => $now, 'sent_at' => $now, 'approved_by_user_id' => auth()->id(), 'updated_at' => $now]);
        abort_unless($updated > 0, 422, 'Hanya pesanan berstatus draf yang bisa disetujui.');
        $this->audit($tenant->id, $outlet->id, 'purchase_order.approved', $id, ['status' => 'ordered'], $now);
    }

    public function cancel(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $now = now($tenant->timezone);
        $order = DB::table('purchase_orders')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('id', $id)->first();
        abort_unless($order && in_array($order->status, ['draft', 'ordered'], true), 422, 'Pesanan ini tidak bisa dibatalkan.');
        DB::table('purchase_orders')->where('id', $id)->update(['status' => 'cancelled', 'cancel_reason' => $data['reason'], 'updated_at' => $now]);
        $this->audit($tenant->id, $outlet->id, 'purchase_order.cancelled', $id, ['reason' => $data['reason']], $now);

        return back()->with('success', 'Pesanan beli dibatalkan.');
    }

    public function receive(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['quantities' => ['required', 'array'], 'quantities.*' => ['nullable', 'numeric', 'min:0', 'max:999999'],            'supplier_invoice_number' => ['nullable', 'string', 'max:128'],
            'batches' => ['nullable', 'array'], 'batches.*.number' => ['nullable', 'string', 'max:64'], 'batches.*.expires_on' => ['nullable', 'date_format:Y-m-d']]);
        $this->receiveOrder($tenant, $outlet, $id, $data);

        return redirect()->route('purchasing.index')->with('success', 'Barang diterima. Stok bertambah dan tagihan supplier sudah dibuat.');
    }

    /**
     * Terima barang atas PO yang sudah disetujui: penerimaan, stok, tagihan, dan jurnal dalam satu transaksi.
     *
     * @param  array{quantities: array<string, mixed>, supplier_invoice_number?: ?string, batches?: array<string, array<string, mixed>>}  $data
     */
    public function receiveOrder(object $tenant, object $outlet, string $id, array $data): void
    {
        DB::transaction(function () use ($tenant, $outlet, $id, $data) {
            $now = now($tenant->timezone);
            AccountingPeriod::assertOpen($tenant->id, $now);
            $order = DB::table('purchase_orders')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('id', $id)->lockForUpdate()->first();
            abort_unless($order && in_array($order->status, ['ordered', 'partially_received'], true), 422, 'Pesanan ini belum bisa menerima barang.');
            $supplier = DB::table('suppliers')->where('id', $order->supplier_id)->first();
            $items = DB::table('purchase_order_items')->where('purchase_order_id', $id)->lockForUpdate()->get()->keyBy('id');
            $receiveLines = [];
            foreach ($data['quantities'] as $itemId => $quantity) {
                $quantity = round((float) $quantity, 4);
                if ($quantity <= 0) {
                    continue;
                }                $item = $items->get($itemId);
                if (! $item) {
                    throw ValidationException::withMessages(['quantities' => 'Ada barang yang bukan bagian dari pesanan ini.']);
                }                $remaining = round((float) $item->ordered_quantity - (float) $item->received_quantity, 4);
                if ($quantity > $remaining) {
                    throw ValidationException::withMessages(['quantities' => $item->name_snapshot.': jumlah melebihi sisa pesanan ('.rtrim(rtrim(number_format($remaining, 4, '.', ''), '0'), '.').').']);
                }                $receiveLines[] = [$item, $quantity];
            }            if ($receiveLines === []) {
                throw ValidationException::withMessages(['quantities' => 'Isi jumlah barang yang diterima.']);
            }
            $batchProducts = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')
                ->leftJoin('product_categories', 'product_categories.id', '=', 'products.category_id')->where('products.tenant_id', $tenant->id)
                ->whereIn('product_variants.id', collect($receiveLines)->map(fn ($line) => $line[0]->product_variant_id)->filter()->unique()->all())
                ->get(['product_variants.id as variant_id', 'products.id as product_id', 'products.track_stock', 'products.track_batch', 'product_categories.name as category_name'])->keyBy('variant_id');
            $autoTrackedProducts = [];
            $receiptId = (string) Str::uuid();
            $receiptNumber = $this->nextNumber($tenant->id, $outlet->id, 'goods_receipt', 'GRN', $now);
            DB::table('goods_receipts')->insert(['id' => $receiptId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'purchase_order_id' => $id,                'supplier_id' => $order->supplier_id, 'receipt_number' => $receiptNumber, 'status' => 'posted', 'received_at' => $now,                'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);
            $billTotal = 0.0;
            $stockTotal = 0.0;
            $assetTotal = 0.0;
            $expenseTotal = 0.0;
            $newAssetIds = [];
            $threshold = AssetRegistry::capitalizationThreshold($tenant->id);
            $billItems = [];
            foreach ($receiveLines as [$item, $quantity]) {
                $lineValue = round($quantity * (float) $item->unit_cost, 2);
                $billTotal += $lineValue;
                $receiptItemId = (string) Str::uuid();
                DB::table('goods_receipt_items')->insert(['id' => $receiptItemId, 'tenant_id' => $tenant->id, 'goods_receipt_id' => $receiptId, 'purchase_order_item_id' => $item->id,                    'product_variant_id' => $item->product_variant_id, 'name_snapshot' => $item->name_snapshot, 'quantity' => $quantity,                    'unit_id' => $item->unit_id, 'base_quantity' => $quantity, 'unit_cost' => $item->unit_cost, 'condition' => 'good',                    'created_at' => $now, 'updated_at' => $now]);
                DB::table('purchase_order_items')->where('id', $item->id)->update(['received_quantity' => round((float) $item->received_quantity + $quantity, 4), 'updated_at' => $now]);
                $billItems[] = ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'goods_receipt_item_id' => $receiptItemId,                    'product_variant_id' => $item->product_variant_id, 'description_snapshot' => $item->name_snapshot,                    'quantity' => $quantity, 'unit_cost' => $item->unit_cost, 'line_total' => $lineValue, 'created_at' => $now, 'updated_at' => $now];
                if (($item->line_type ?? 'stock') === 'asset') {
                    if (fmod((float) $quantity, 1.0) !== 0.0) {
                        throw ValidationException::withMessages(['quantities' => $item->name_snapshot.': aset hanya bisa diterima dalam jumlah bulat.']);
                    }
                    if ($threshold > 0 && (float) $item->unit_cost < $threshold) {
                        $expenseTotal += $lineValue;
                    } else {
                        $assetTotal += $lineValue;
                        for ($unitNumber = 0; $unitNumber < (int) $quantity; $unitNumber++) {
                            $newAssetIds[] = AssetRegistry::create($tenant, $outlet->id, ['name' => $item->name_snapshot, 'category' => $item->asset_category ?: 'other', 'purchase_date' => $now->toDateString(), 'purchase_cost' => (float) $item->unit_cost,
                                'useful_life_months' => (int) ($item->asset_useful_life_months ?: 60), 'supplier_id' => $order->supplier_id], $now);
                        }
                    }

                    continue;
                }
                $stockTotal += $lineValue;
                    $batchProduct = $batchProducts->get($item->product_variant_id);
                    if ($batchProduct && (bool) $batchProduct->track_stock && StockBatches::categoryRequiresExpiry($batchProduct->category_name) && ! (bool) $batchProduct->track_batch && ! isset($autoTrackedProducts[$batchProduct->product_id])) {
                        StockBatches::enable($tenant->id, $batchProduct->product_id, $now);
                        $autoTrackedProducts[$batchProduct->product_id] = true;
                    }
                    $movementId = $this->increaseStock($tenant->id, $outlet->id, $item, $quantity, $lineValue, $receiptId, $receiptItemId, $now);
                    if ($item->product_variant_id && StockBatches::tracked($tenant->id, $item->product_variant_id)) {
                        $batchInput = $data['batches'][$item->id] ?? [];
                        if (empty($batchInput['expires_on'])) {
                            throw ValidationException::withMessages(['batches' => $item->name_snapshot.': isi tanggal kedaluwarsa karena produk ini dilacak batch.']);
                        }
                        StockBatches::receive($tenant->id, $outlet->id, $item->product_variant_id, $quantity, (float) $item->unit_cost, $batchInput['number'] ?? $receiptNumber, $batchInput['expires_on'], 'goods_receipt', $receiptId, $movementId, $now);
                    }
            }            $billId = (string) Str::uuid();
            $terms = (int) ($supplier->payment_terms_days ?? 0);
            DB::table('supplier_bills')->insert(['id' => $billId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'supplier_id' => $order->supplier_id,                'purchase_order_id' => $id, 'bill_number' => $this->nextNumber($tenant->id, $outlet->id, 'supplier_bill', 'BILL', $now),                'supplier_invoice_number' => $data['supplier_invoice_number'] ?? null, 'status' => 'open', 'billed_at' => $now,                'due_at' => $now->copy()->addDays($terms)->toDateString(), 'subtotal' => $billTotal, 'discount_total' => 0,                'total' => $billTotal, 'paid_total' => 0, 'balance_due' => $billTotal, 'created_at' => $now, 'updated_at' => $now]);
            foreach ($billItems as $billItem) {
                DB::table('supplier_bill_items')->insert($billItem + ['supplier_bill_id' => $billId]);
            }            $inventory = DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', '1100')->first();
            $payable = DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', '2010')->first();
            if (! $inventory || ! $payable) {
                throw ValidationException::withMessages(['quantities' => 'Akun persediaan atau hutang supplier belum disiapkan.']);
            }            $journalLines = [];
            if ($stockTotal > 0) {
                $journalLines[] = [$inventory->id, $stockTotal, 0];
            }
            if ($assetTotal > 0) {
                $journalLines[] = [AssetRegistry::account($tenant->id, '1500', 'Aset Tetap', 'asset', 'debit', $now)->id, $assetTotal, 0];
            }
            if ($expenseTotal > 0) {
                $journalLines[] = [AssetRegistry::account($tenant->id, '6060', 'Perlengkapan & kemasan', 'expense', 'debit', $now)->id, $expenseTotal, 0];
            }
            $journalLines[] = [$payable->id, 0, $billTotal];
            $receiptJournalId = $this->postJournal($tenant->id, $outlet->id, 'PUR-'.$receiptNumber, 'Penerimaan barang '.$receiptNumber, 'goods_receipt', $receiptId, 'goods-receipt:'.$receiptId.':journal', $journalLines, $now);
            if ($newAssetIds !== []) {
                DB::table('business_assets')->whereIn('id', $newAssetIds)->update(['acquisition_journal_entry_id' => $receiptJournalId]);
            }
            $fullyReceived = DB::table('purchase_order_items')->where('purchase_order_id', $id)->whereColumn('received_quantity', '<', 'ordered_quantity')->doesntExist();
            DB::table('purchase_orders')->where('id', $id)->update(['status' => $fullyReceived ? 'received' : 'partially_received', 'updated_at' => $now]);
            $this->audit($tenant->id, $outlet->id, 'purchase_order.received', $id, ['receipt' => $receiptNumber, 'value' => $billTotal], $now);
        }, attempts: 3);
    }

    public function pay(Request $request, string $billId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate([
            'method' => ['required', 'in:cash,bank_transfer'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:99999999999999'],
            'payment_proof' => ['required_if:method,bank_transfer', 'nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ]);
        $proofPath = $this->storeSupplierPaymentProof($request, $tenant->id, $data['method']);

        try {
            $orderId = DB::transaction(function () use ($tenant, $outlet, $billId, $data, $proofPath) {
                $now = now($tenant->timezone);
                AccountingPeriod::assertOpen($tenant->id, $now);
                $bill = DB::table('supplier_bills')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('id', $billId)->lockForUpdate()->first();
                abort_unless($bill && in_array($bill->status, ['open', 'partial'], true), 422, 'Tagihan ini sudah lunas atau tidak bisa dibayar.');
                $amount = round((float) $data['amount'], 2);
                if ($amount > round((float) $bill->balance_due, 2)) {
                    throw ValidationException::withMessages(['amount' => 'Nominal melebihi sisa tagihan.']);
                }
                $this->recordSupplierBillPayment($tenant->id, $outlet->id, $bill, $data['method'], $amount, $now, $proofPath);

                return $bill->purchase_order_id;
            }, attempts: 3);
        } catch (Throwable $exception) {
            if ($proofPath) {
                Storage::disk('local')->delete($proofPath);
            }

            throw $exception;
        }

        return redirect()->route('purchasing.index')->with('success', 'Pembayaran supplier berhasil dicatat.');
    }

    public function payAllBills(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate([
            'method' => ['required', 'in:cash,bank_transfer'],
            'payment_proof' => ['required_if:method,bank_transfer', 'nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ]);
        $proofPath = $this->storeSupplierPaymentProof($request, $tenant->id, $data['method']);

        try {
            $result = DB::transaction(function () use ($tenant, $outlet, $id, $data, $proofPath) {
                $now = now($tenant->timezone);
                AccountingPeriod::assertOpen($tenant->id, $now);

                $order = DB::table('purchase_orders')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('id', $id)->lockForUpdate()->first();
                abort_unless($order, 404);

                $bills = DB::table('supplier_bills')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)
                    ->where('purchase_order_id', $order->id)->whereIn('status', ['open', 'partial'])->where('balance_due', '>', 0)
                    ->orderBy('billed_at')->lockForUpdate()->get();

                if ($bills->isEmpty()) {
                    throw ValidationException::withMessages(['bills' => 'Tidak ada sisa tagihan supplier yang perlu dibayar.']);
                }

                $totalPaid = 0.0;
                foreach ($bills as $bill) {
                    $amount = round((float) $bill->balance_due, 2);
                    $this->recordSupplierBillPayment($tenant->id, $outlet->id, $bill, $data['method'], $amount, $now, $proofPath);
                    $totalPaid += $amount;
                }

                return ['order_id' => $order->id, 'count' => $bills->count(), 'amount' => round($totalPaid, 2)];
            }, attempts: 3);
        } catch (Throwable $exception) {
            if ($proofPath) {
                Storage::disk('local')->delete($proofPath);
            }

            throw $exception;
        }

        return redirect()->route('purchasing.index')->with('success', $result['count'].' tagihan supplier berhasil dibayar sekaligus (Rp '.number_format($result['amount'], 0, ',', '.').').');
    }

    public function supplierBillPaymentProof(Request $request, string $billId, string $paymentId): StreamedResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $metadata = DB::table('payments')->join('payment_allocations', 'payment_allocations.payment_id', '=', 'payments.id')
            ->join('supplier_bills', 'supplier_bills.id', '=', 'payment_allocations.supplier_bill_id')
            ->where('payments.tenant_id', $tenant->id)->where('supplier_bills.tenant_id', $tenant->id)
            ->where('supplier_bills.outlet_id', $outlet->id)->where('supplier_bills.id', $billId)->where('payments.id', $paymentId)
            ->value('payments.metadata');
        abort_unless($metadata, 404);

        $path = (json_decode($metadata, true) ?: [])['proof_path'] ?? null;
        abort_unless(is_string($path) && str_starts_with($path, 'payment-proofs/'.$tenant->id.'/') && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, basename($path));
    }

    private function recordSupplierBillPayment(string $tenantId, string $outletId, object $bill, string $method, float $amount, Carbon $now, ?string $proofPath = null): void
    {
        $accountType = $method === 'cash' ? 'cash' : 'bank';
        $cashAccount = DB::table('cash_accounts')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('type', $accountType)->where('is_active', true)->first();
        if (! $cashAccount || ! $cashAccount->chart_account_id) {
            throw ValidationException::withMessages(['method' => 'Akun metode pembayaran belum disiapkan.']);
        }

        $payable = DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->where('code', '2010')->first();
        if (! $payable) {
            throw ValidationException::withMessages(['method' => 'Akun hutang supplier belum disiapkan.']);
        }

        $sequence = DB::table('payment_allocations')->where('tenant_id', $tenantId)->where('supplier_bill_id', $bill->id)->count() + 1;
        $paymentNumber = 'PAYS-'.$bill->bill_number.'-'.str_pad((string) $sequence, 2, '0', STR_PAD_LEFT);
        $paymentId = (string) Str::uuid();
        $openShift = $method === 'cash' ? DB::table('cash_shifts')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('cashier_user_id', auth()->id())->where('status', 'open')->first() : null;

        DB::table('payments')->insert([
            'id' => $paymentId, 'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'cash_shift_id' => $openShift?->id,
            'cash_account_id' => $cashAccount->id, 'confirmed_by_user_id' => auth()->id(), 'payment_number' => $paymentNumber,
            'method' => $method, 'status' => 'confirmed', 'amount' => $amount, 'received_at' => $now, 'confirmed_at' => $now,
            'idempotency_key' => 'supplier-bill:'.$bill->id.':'.$sequence,
            'metadata' => $proofPath ? json_encode(['proof_path' => $proofPath]) : null,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        DB::table('payment_allocations')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'payment_id' => $paymentId,
            'supplier_bill_id' => $bill->id, 'amount' => $amount, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $paid = round((float) $bill->paid_total + $amount, 2);
        $balance = round((float) $bill->total - $paid, 2);
        DB::table('supplier_bills')->where('id', $bill->id)->update([
            'paid_total' => $paid, 'balance_due' => $balance, 'status' => $balance <= 0 ? 'paid' : 'partial', 'updated_at' => $now,
        ]);

        $this->postJournal($tenantId, $outletId, 'PAY-'.$paymentNumber, 'Pembayaran tagihan '.$bill->bill_number, 'supplier_payment', $paymentId,
            'supplier-payment:'.$paymentId.':journal', [[$payable->id, $amount, 0], [$cashAccount->chart_account_id, 0, $amount]], $now);
        $this->audit($tenantId, $outletId, 'supplier_bill.paid', $bill->id, ['amount' => $amount, 'payment' => $paymentNumber], $now);
    }

    private function storeSupplierPaymentProof(Request $request, string $tenantId, string $method): ?string
    {
        if (! $request->hasFile('payment_proof')) {
            return null;
        }
        if ($method !== 'bank_transfer') {
            throw ValidationException::withMessages(['payment_proof' => 'Lampiran bukti hanya digunakan untuk transfer bank.']);
        }

        $file = $request->file('payment_proof');
        $extension = $file->extension();

        return $file->storeAs('payment-proofs/'.$tenantId, Str::uuid().'.'.$extension, 'local');
    }

    /**     * Stok bertambah dengan biaya rata-rata bergerak; buku besar stok bersifat append-only.     */
    private function increaseStock(string $tenantId, string $outletId, object $item, float $quantity, float $value, string $receiptId, string $receiptItemId, $now): string
    {
        $balance = DB::table('stock_balances')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('product_variant_id', $item->product_variant_id)->lockForUpdate()->first();
        DB::table('stock_movements')->insert(['id' => $movementId = (string) Str::uuid(), 'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'product_variant_id' => $item->product_variant_id,            'occurred_at' => $now, 'movement_type' => 'purchase_receipt', 'quantity_delta' => $quantity, 'unit_cost' => $item->unit_cost,            'value_delta' => $value, 'source_type' => 'goods_receipt', 'source_id' => $receiptId, 'source_line_id' => $receiptItemId,            'idempotency_key' => 'goods-receipt:'.$receiptItemId, 'created_by_user_id' => auth()->id(), 'reason' => 'Penerimaan barang',            'created_at' => $now, 'updated_at' => $now]);
        if (! $balance) {
            DB::table('stock_balances')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'product_variant_id' => $item->product_variant_id,                'quantity_on_hand' => $quantity, 'inventory_value' => $value, 'average_cost' => $item->unit_cost, 'version' => 0,                'created_at' => $now, 'updated_at' => $now]);
        } else {
            $newQuantity = round((float) $balance->quantity_on_hand + $quantity, 4);
            $newValue = round((float) $balance->inventory_value + $value, 2);
            DB::table('stock_balances')->where('id', $balance->id)->update(['quantity_on_hand' => $newQuantity, 'inventory_value' => $newValue,                'average_cost' => $newQuantity > 0 ? round($newValue / $newQuantity, 2) : $item->unit_cost,                'version' => $balance->version + 1, 'updated_at' => $now]);
        }        DB::table('product_variants')->where('id', $item->product_variant_id)->update(['cost_price' => $item->unit_cost, 'updated_at' => $now]);

        return $movementId;
    }

    /**     * @param  array<int, array{0: string, 1: float, 2: float}>  $lines  [account_id, debit, credit]     */
    private function postJournal(string $tenantId, string $outletId, string $number, string $description, string $sourceType, string $sourceId, string $idempotencyKey, array $lines, $now): string
    {
        $entryId = (string) Str::uuid();
        DB::table('journal_entries')->insert(['id' => $entryId, 'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'entry_number' => $number, 'entry_date' => $now->toDateString(),            'status' => 'posted', 'description' => $description, 'source_type' => $sourceType, 'source_id' => $sourceId,            'idempotency_key' => $idempotencyKey, 'posted_at' => $now, 'posted_by_user_id' => auth()->id(),            'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);
        foreach ($lines as [$accountId, $debit, $credit]) {
            DB::table('journal_lines')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'journal_entry_id' => $entryId, 'account_id' => $accountId,                'description' => $description, 'debit' => round($debit, 2), 'credit' => round($credit, 2), 'created_at' => $now, 'updated_at' => $now]);
        }

        return $entryId;
    }

    private function nextNumber(string $tenantId, string $outletId, string $type, string $prefix, $now): string
    {
        $period = $now->format('Y');
        $scope = ['tenant_id' => $tenantId, 'outlet_id' => $outletId, 'document_type' => $type, 'period_key' => $period];
        $counter = DB::table('document_counters')->where($scope)->lockForUpdate()->first();
        if (! $counter) {
            DB::table('document_counters')->insert($scope + ['id' => (string) Str::uuid(), 'prefix' => $prefix, 'next_number' => 1, 'padding' => 5, 'created_at' => $now, 'updated_at' => $now]);
            $counter = DB::table('document_counters')->where($scope)->lockForUpdate()->first();
        }        DB::table('document_counters')->where('id', $counter->id)->update(['next_number' => $counter->next_number + 1, 'updated_at' => $now]);

        return ($counter->prefix ?: $prefix).'/'.$period.'/'.str_pad((string) $counter->next_number, $counter->padding, '0', STR_PAD_LEFT);
    }

    /**     * @param  array<string, mixed>  $after     */
    private function audit(string $tenantId, string $outletId, string $action, string $subjectId, array $after, $now): void
    {
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'actor_user_id' => auth()->id(),            'action' => $action, 'subject_type' => str_starts_with($action, 'supplier_bill') ? 'supplier_bill' : 'purchase_order',            'subject_id' => $subjectId, 'after' => json_encode($after), 'occurred_at' => $now]);
    }
}
