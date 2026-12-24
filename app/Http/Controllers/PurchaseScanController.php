<?php

namespace App\Http\Controllers;

use App\Support\AiPurchaseDrafter;
use App\Support\PriceAdvisor;
use App\Support\ProductMatcher;
use App\Support\StockBatches;
use App\Support\SupplierPrices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

class PurchaseScanController extends Controller
{
    private const NEW_PRODUCT = '__new__';

    private const ASSET = '__asset__';

    /** Baca nota pemasok dari foto atau teks, cocokkan pemasok dan produk, lalu tampilkan halaman periksa. Belum menyimpan apa pun. */
    public function scan(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['text' => ['nullable', 'string', 'max:4000', 'required_without:photo'], 'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:4096', 'required_without:text']]);
        try {
            $draft = $request->hasFile('photo')
                ? AiPurchaseDrafter::fromImage($tenant, auth()->id(), $request->file('photo'))
                : AiPurchaseDrafter::fromText($tenant, auth()->id(), trim((string) $data['text']));
        } catch (RuntimeException $e) {
            return redirect()->route('purchasing.index')->withErrors(['scan' => $e->getMessage()]);
        }
        $request->session()->put('purchase_scan', $this->match($tenant->id, $draft));

        return redirect()->route('purchasing.scan.review');
    }

    public function review(Request $request): View|RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $scan = $request->session()->get('purchase_scan');
        if (! is_array($scan)) {
            return redirect()->route('purchasing.index')->withErrors(['scan' => 'Tidak ada nota yang sedang diperiksa. Baca nota dulu.']);
        }
        $suppliers = DB::table('suppliers')->where('tenant_id', $tenant->id)->where('is_active', true)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']);
        $catalog = $this->catalog($tenant->id);

        $units = DB::table('units')->where('tenant_id', $tenant->id)->orderBy('name')->get(['id', 'name', 'symbol']);

        return view('purchasing.scan-review', ['scan' => $scan, 'suppliers' => $suppliers, 'catalog' => $catalog, 'units' => $units, 'categories' => DB::table('product_categories')->where('tenant_id', $tenant->id)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']), 'newProduct' => self::NEW_PRODUCT]);
    }

    public function create(Request $request, PurchasingController $purchasing): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate([
            'supplier_id' => ['required', 'uuid'], 'supplier_invoice_number' => ['nullable', 'string', 'max:80'], 'supplier_invoice_date' => ['nullable', 'date', 'before_or_equal:today'],
            'receive_now' => ['nullable', 'boolean'], 'items' => ['required', 'array', 'min:1', 'max:100'], 'items.*.include' => ['nullable', 'boolean'], 'items.*.variant_id' => ['nullable', 'string', 'max:40'],
            'items.*.name' => ['nullable', 'string', 'max:160'], 'items.*.quantity' => ['nullable', 'numeric', 'gt:0', 'max:999999'], 'items.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'items.*.new_name' => ['nullable', 'string', 'max:160'], 'items.*.new_unit_id' => ['nullable', 'uuid'], 'items.*.new_price' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'items.*.new_category_id' => ['nullable', 'uuid'], 'items.*.new_sku' => ['nullable', 'string', 'max:80'], 'items.*.new_barcode' => ['nullable', 'string', 'max:128'],
            'items.*.asset_category' => ['nullable', 'in:'.implode(',', array_keys(AssetController::CATEGORIES))], 'items.*.useful_life_months' => ['nullable', 'integer', 'min:1', 'max:600'],
            'items.*.batch_number' => ['nullable', 'string', 'max:64'], 'items.*.expires_on' => ['nullable', 'date_format:Y-m-d'],
        ]);
        abort_unless(DB::table('suppliers')->where('tenant_id', $tenant->id)->where('id', $data['supplier_id'])->exists(), 404);
        $rows = collect($data['items'])->filter(fn (array $row) => ! empty($row['include']))->values();
        if ($rows->isEmpty()) {
            throw ValidationException::withMessages(['items' => 'Centang minimal satu baris untuk dimasukkan ke pesanan.']);
        }
        foreach ($rows as $row) {
            $variant = (string) ($row['variant_id'] ?? '');
            if (($variant !== self::NEW_PRODUCT && $variant !== self::ASSET && ! Str::isUuid($variant)) || ! isset($row['quantity'], $row['unit_cost'])) {
                throw ValidationException::withMessages(['items' => 'Setiap baris yang dicentang harus punya produk, jumlah, dan harga. Pilih produk yang cocok, pilih "Buat produk baru", atau hilangkan centangnya.']);
            }
            if ($variant === self::NEW_PRODUCT && (blank($row['new_name'] ?? null) || blank($row['new_unit_id'] ?? null) || ! isset($row['new_price']))) {
                throw ValidationException::withMessages(['items' => 'Produk baru perlu nama, satuan, dan harga jual.']);
            }
        }
        $invoice = trim((string) ($data['supplier_invoice_number'] ?? ''));
        if ($invoice !== '') {
            $existing = DB::table('purchase_orders')->where('tenant_id', $tenant->id)->where('supplier_id', $data['supplier_id'])->where('supplier_invoice_number', $invoice)->where('status', '!=', 'cancelled')->value('po_number');
            if ($existing !== null && ! $request->boolean('confirm_duplicate')) {
                return back()->withInput()->withErrors(['items' => "Nota $invoice dari pemasok ini sudah tercatat di $existing. Centang \"tetap buat\" bila memang berbeda."])->with('duplicate_invoice', true);
            }
        }
        $receiveNow = $request->boolean('receive_now');
        $orderId = DB::transaction(function () use ($tenant, $outlet, $data, $rows, $invoice, $receiveNow, $purchasing) {
            $now = now($tenant->timezone);
            $rows = $rows->map(function (array $row) use ($tenant, $outlet, $now) {
                if ($row['variant_id'] === self::ASSET) {
                    return $row;
                }
                if ($row['variant_id'] === self::NEW_PRODUCT) {
                    $row['variant_id'] = $this->createProduct($tenant, $outlet, $row, $now);
                }

                return $row;
            });
            $orderId = $purchasing->createDraftOrder($tenant, $outlet, [
                'supplier_id' => $data['supplier_id'], 'supplier_invoice_number' => $invoice !== '' ? $invoice : null, 'supplier_invoice_date' => $data['supplier_invoice_date'] ?? null, 'source' => 'scan',
                'items' => $rows->map(fn (array $row) => $row['variant_id'] === self::ASSET
                    ? ['asset' => true, 'name' => $row['name'] ?? 'Aset', 'asset_category' => $row['asset_category'] ?? 'other', 'useful_life_months' => $row['useful_life_months'] ?? 60, 'quantity' => $row['quantity'], 'unit_cost' => $row['unit_cost']]
                    : ['variant_id' => $row['variant_id'], 'quantity' => $row['quantity'], 'unit_cost' => $row['unit_cost']])->all(),
            ]);
            foreach ($rows as $row) {
                $alias = ProductMatcher::normalize((string) ($row['name'] ?? ''));
                if ($alias !== '' && $row['variant_id'] !== self::ASSET) {
                    DB::table('purchase_item_aliases')->updateOrInsert(['tenant_id' => $tenant->id, 'supplier_id' => $data['supplier_id'], 'alias' => Str::limit($alias, 200, '')],
                        ['id' => (string) Str::uuid(), 'product_variant_id' => $row['variant_id'], 'created_at' => $now, 'updated_at' => $now]);
                }
            }
            if ($receiveNow) {
                $purchasing->approveOrder($tenant, $outlet, $orderId);
                $quantities = [];
                $batches = [];
                foreach (DB::table('purchase_order_items')->where('purchase_order_id', $orderId)->get() as $item) {
                    $quantities[$item->id] = (float) $item->ordered_quantity;
                    $source = $rows->first(fn (array $row) => $row['variant_id'] === $item->product_variant_id && filled($row['expires_on'] ?? null));
                    if ($source !== null) {
                        $batches[$item->id] = ['number' => $source['batch_number'] ?? null, 'expires_on' => $source['expires_on']];
                    }
                }
                $purchasing->receiveOrder($tenant, $outlet, $orderId, ['quantities' => $quantities, 'supplier_invoice_number' => $invoice !== '' ? $invoice : null, 'batches' => $batches]);
            }

            return $orderId;
        }, attempts: 3);
        $request->session()->forget('purchase_scan');

        return redirect()->route('purchasing.show', $orderId)->with('success', $receiveNow
            ? 'Barang diterima langsung dari nota. Stok bertambah dan tagihan pemasok sudah dibuat.'
            : 'Draf pesanan dibuat dari nota. Periksa, lalu Setujui & pesan, dan terima barang saat tiba.');
    }

    /** Buat produk baru (stok awal 0; stok masuk lewat penerimaan barang) dan kembalikan id variannya. */
    private function createProduct(object $tenant, object $outlet, array $row, Carbon $now): string
    {
        $name = trim(strip_tags((string) $row['new_name']));
        abort_unless(DB::table('units')->where('tenant_id', $tenant->id)->where('id', $row['new_unit_id'])->exists(), 422);
        if (DB::table('products')->where('tenant_id', $tenant->id)->whereNull('deleted_at')->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            throw ValidationException::withMessages(['items' => "Produk \"$name\" sudah ada. Pilih dari daftar produk, jangan dibuat ulang."]);
        }
        $categoryName = null;
        if (filled($row['new_category_id'] ?? null)) {
            $categoryName = DB::table('product_categories')->where('tenant_id', $tenant->id)->where('id', $row['new_category_id'])->whereNull('deleted_at')->value('name');
            abort_unless($categoryName !== null, 422, 'Kategori produk tidak ditemukan.');
        }
        $sku = trim((string) ($row['new_sku'] ?? '')) ?: 'SKU-'.Str::upper(Str::random(8));
        if (DB::table('products')->where('tenant_id', $tenant->id)->where('sku', $sku)->exists()) {
            throw ValidationException::withMessages(['items' => "SKU $sku sudah dipakai produk lain."]);
        }
        $barcode = trim((string) ($row['new_barcode'] ?? ''));
        if ($barcode !== '' && DB::table('product_barcodes')->where('tenant_id', $tenant->id)->where('barcode', $barcode)->exists()) {
            throw ValidationException::withMessages(['items' => "Barcode $barcode sudah dipakai produk lain."]);
        }
        $trackBatch = StockBatches::categoryRequiresExpiry($categoryName);
        $productId = (string) Str::uuid();
        $variantId = (string) Str::uuid();
        $cost = (float) $row['unit_cost'];
        DB::table('products')->insert(['id' => $productId, 'tenant_id' => $tenant->id, 'category_id' => $row['new_category_id'] ?? null, 'base_unit_id' => $row['new_unit_id'], 'sku' => $sku, 'name' => $name, 'product_type' => 'stocked', 'track_stock' => true, 'track_batch' => false,
            'show_in_product_stock' => true, 'allow_negative_stock' => false, 'is_weighed' => false, 'is_serialized' => false, 'min_stock' => 0, 'is_favorite' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('product_variants')->insert(['id' => $variantId, 'tenant_id' => $tenant->id, 'product_id' => $productId, 'name' => 'Default', 'sku' => $sku, 'cost_price' => $cost, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('product_prices')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'product_variant_id' => $variantId, 'outlet_id' => $outlet->id, 'unit_id' => $row['new_unit_id'], 'price_type' => 'retail', 'price' => $row['new_price'], 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('stock_balances')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'product_variant_id' => $variantId, 'quantity_on_hand' => 0, 'inventory_value' => 0, 'average_cost' => $cost, 'version' => 0, 'created_at' => $now, 'updated_at' => $now]);
        if ($barcode !== '') {
            DB::table('product_barcodes')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'product_variant_id' => $variantId, 'unit_id' => $row['new_unit_id'], 'barcode' => $barcode, 'type' => 'internal', 'is_primary' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
        if ($trackBatch) {
            StockBatches::enable($tenant->id, $productId, $now);
        }

        return $variantId;
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    private function match(string $tenantId, array $draft): array
    {
        $suppliers = DB::table('suppliers')->where('tenant_id', $tenantId)->where('is_active', true)->whereNull('deleted_at')->get(['id', 'name']);
        $supplier = $draft['supplier_name'] !== '' ? ProductMatcher::matchSupplier($suppliers, $draft['supplier_name']) : null;
        $catalog = $this->catalog($tenantId);
        $aliases = $supplier === null ? [] : DB::table('purchase_item_aliases')->where('tenant_id', $tenantId)->where('supplier_id', $supplier['id'])->pluck('product_variant_id', 'alias')->all();
        $packs = collect($catalog)->pluck('pack', 'id');
        $history = $supplier === null ? collect() : SupplierPrices::forVariants($tenantId, array_column($catalog, 'id'))->where('supplier_id', $supplier['id'])->keyBy('variant_id');
        $units = DB::table('units')->where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name', 'symbol']);
        $lines = [];
        foreach ($draft['lines'] as $line) {
            $candidates = ProductMatcher::matchProducts($catalog, $line['name'], $aliases);
            $variantId = ProductMatcher::autoPick($candidates);
            $quantity = $line['quantity'];
            $unitCost = $line['unit_cost'];
            $note = null;
            $pack = $variantId !== null ? (int) ($packs[$variantId] ?? 0) : 0;
            if ($pack > 1 && in_array($line['unit'], AiPurchaseDrafter::PACK_WORDS, true)) {
                $quantity = round($quantity * $pack, 4);
                $unitCost = round($unitCost / $pack, 2);
                $note = "Nota {$line['quantity']} {$line['unit']} dikonversi ke $quantity satuan dasar (isi $pack per kemasan).";
            } elseif (in_array($line['unit'], AiPurchaseDrafter::PACK_WORDS, true)) {
                $note = "Satuan nota \"{$line['unit']}\": pastikan jumlah dan harga sesuai satuan dasar produk.";
            }
            $guessedUnit = $units->first(fn ($unit) => mb_strtolower((string) $unit->symbol) === $line['unit'] || mb_strtolower((string) $unit->name) === $line['unit'])
                ?? $units->first(fn ($unit) => mb_strtolower((string) $unit->symbol) === 'pcs') ?? $units->first();
            $priceNote = $variantId !== null ? SupplierPrices::changeNote($history->get($variantId)?->last_cost, (float) $unitCost) : null;
            $note = trim(($note ?? '').' '.($priceNote ?? '')) ?: null;
            $lines[] = ['name' => $line['name'], 'unit' => $line['unit'], 'quantity' => $quantity, 'unit_cost' => $unitCost, 'variant_id' => $variantId, 'candidates' => $candidates, 'note' => $note,
                'new_unit_id' => $guessedUnit?->id, 'new_price' => $unitCost > 0 ? PriceAdvisor::roundUp($unitCost * 1.25) : 0];
        }
        $warnings = $draft['warnings'];
        if ($supplier === null) {
            $warnings[] = $draft['supplier_name'] !== '' ? "Pemasok \"{$draft['supplier_name']}\" belum cocok dengan daftar pemasok. Pilih sendiri atau tambahkan di halaman pemasok." : 'Nama pemasok tidak terbaca, pilih sendiri.';
        }
        if (collect($lines)->contains(fn (array $line) => $line['variant_id'] === null)) {
            $warnings[] = 'Sebagian barang belum cocok dengan produk. Pilih produknya, atau hilangkan centang baris itu.';
        }

        return ['supplier_id' => $supplier['id'] ?? null, 'supplier_name' => $draft['supplier_name'], 'invoice_number' => $draft['invoice_number'], 'invoice_date' => $draft['invoice_date'], 'total' => $draft['total'], 'lines' => $lines, 'warnings' => $warnings];
    }

    /**
     * @return list<array{id: string, label: string, sku: ?string, pack: int}>
     */
    private function catalog(string $tenantId): array
    {
        return DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('products.tenant_id', $tenantId)->where('products.track_stock', true)->whereNull('products.deleted_at')->orderBy('products.name')->limit(3000)
            ->get(['product_variants.id', 'products.name as product_name', 'product_variants.name as variant_name', 'product_variants.sku as variant_sku', 'products.purchase_pack_size'])
            ->map(fn ($row) => ['id' => (string) $row->id, 'label' => $row->product_name.($row->variant_name && $row->variant_name !== 'Default' ? ' — '.$row->variant_name : ''), 'sku' => $row->variant_sku, 'pack' => (int) $row->purchase_pack_size])->all();
    }
}
