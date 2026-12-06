<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProductImport
{
    public const COLUMNS = ['nama', 'sku', 'kategori', 'satuan', 'harga_jual', 'harga_beli', 'stok_awal', 'stok_minimum', 'barcode', 'lacak_stok'];

    public const ALIASES = [
        'name' => 'nama', 'nama_produk' => 'nama', 'produk' => 'nama', 'kode' => 'sku', 'category' => 'kategori', 'unit' => 'satuan',
        'harga' => 'harga_jual', 'price' => 'harga_jual', 'modal' => 'harga_beli', 'cost' => 'harga_beli', 'cost_price' => 'harga_beli',
        'stok' => 'stok_awal', 'stock' => 'stok_awal', 'initial_stock' => 'stok_awal', 'min_stock' => 'stok_minimum', 'track_stock' => 'lacak_stok',
    ];

    /** @var array<string, string> */
    public const PREVIEW_COLUMNS = ['name' => 'Nama', 'sku' => 'SKU', 'category_name' => 'Kategori', 'unit_label' => 'Satuan', 'price' => 'Harga jual', 'cost_price' => 'Harga beli', 'initial_stock' => 'Stok awal', 'barcode' => 'Barcode'];

    public static function template(): string
    {
        return "nama,sku,kategori,satuan,harga_jual,harga_beli,stok_awal,stok_minimum,barcode,lacak_stok\n"
            ."Teh Botol 450ml,TEH-450,Minuman,pcs,5000,3500,24,6,8991234567890,ya\n"
            ."Jasa Antar,JASA-ANTAR,Layanan,pcs,10000,0,0,0,,tidak\n";
    }

    /**
     * @param  list<array{line: int, cells: array<string, string>}>  $rows
     * @return list<array{line: int, data: array<string, mixed>, errors: list<string>, notes: list<string>}>
     */
    public static function parse(object $tenant, array $header, array $rows): array
    {
        foreach (['nama', 'harga_jual'] as $required) {
            if (! in_array($required, $header, true)) {
                throw ValidationException::withMessages(['file' => 'Kolom "'.$required.'" tidak ditemukan. Unduh templat untuk melihat judul kolom yang benar.']);
            }
        }
        $units = DB::table('units')->where('tenant_id', $tenant->id)->get(['id', 'name', 'symbol']);
        $unitByKey = [];
        foreach ($units as $unit) {
            $unitByKey[mb_strtolower(trim((string) $unit->name))] = $unit;
            $unitByKey[mb_strtolower(trim((string) $unit->symbol))] = $unit;
        }
        $defaultUnit = $unitByKey['pcs'] ?? $units->first();
        $categories = DB::table('product_categories')->where('tenant_id', $tenant->id)->whereNull('deleted_at')->pluck('id', 'name')->mapWithKeys(fn ($id, $name) => [mb_strtolower($name) => $id])->all();
        $takenSkus = DB::table('products')->where('tenant_id', $tenant->id)->pluck('sku')->map(fn ($sku) => mb_strtolower((string) $sku))->flip()->all();
        $takenBarcodes = DB::table('product_barcodes')->where('tenant_id', $tenant->id)->pluck('barcode')->map(fn ($code) => mb_strtolower((string) $code))->flip()->all();

        $result = [];
        foreach ($rows as $row) {
            $cells = $row['cells'];
            $errors = [];
            $notes = [];
            $name = trim($cells['nama'] ?? '');
            if ($name === '') {
                $errors[] = 'Nama produk wajib diisi.';
            } elseif (mb_strlen($name) > 160) {
                $errors[] = 'Nama produk maksimal 160 karakter.';
            }
            $sku = trim($cells['sku'] ?? '');
            if ($sku !== '') {
                if (mb_strlen($sku) > 80) {
                    $errors[] = 'SKU maksimal 80 karakter.';
                } elseif (isset($takenSkus[mb_strtolower($sku)])) {
                    $errors[] = 'SKU "'.$sku.'" sudah dipakai produk lain atau muncul dua kali di file.';
                } else {
                    $takenSkus[mb_strtolower($sku)] = true;
                }
            }
            $barcode = trim($cells['barcode'] ?? '');
            if ($barcode !== '') {
                if (mb_strlen($barcode) > 128) {
                    $errors[] = 'Barcode maksimal 128 karakter.';
                } elseif (isset($takenBarcodes[mb_strtolower($barcode)])) {
                    $errors[] = 'Barcode "'.$barcode.'" sudah dipakai produk lain atau muncul dua kali di file.';
                } else {
                    $takenBarcodes[mb_strtolower($barcode)] = true;
                }
            }
            $unitKey = mb_strtolower(trim($cells['satuan'] ?? ''));
            $unit = $unitKey === '' ? $defaultUnit : ($unitByKey[$unitKey] ?? null);
            if (! $unit) {
                $errors[] = $unitKey === '' ? 'Belum ada satuan di usaha ini.' : 'Satuan "'.$cells['satuan'].'" tidak dikenal. Tambahkan dulu di pengaturan satuan.';
            }
            $categoryName = trim($cells['kategori'] ?? '');
            $categoryId = $categoryName !== '' ? ($categories[mb_strtolower($categoryName)] ?? null) : null;
            if ($categoryName !== '' && ! $categoryId) {
                $notes[] = 'Kategori baru "'.$categoryName.'" akan dibuat.';
            }
            if (mb_strlen($categoryName) > 100) {
                $errors[] = 'Nama kategori maksimal 100 karakter.';
            }
            $numbers = [];
            foreach (['harga_jual' => 'Harga jual', 'harga_beli' => 'Harga beli', 'stok_awal' => 'Stok awal', 'stok_minimum' => 'Stok minimum'] as $key => $label) {
                $raw = trim($cells[$key] ?? '');
                if ($raw === '') {
                    if ($key === 'harga_jual') {
                        $errors[] = 'Harga jual wajib diisi.';
                    }
                    $numbers[$key] = 0.0;

                    continue;
                }
                $value = CsvTable::number($raw);
                if ($value === null || $value < 0) {
                    $errors[] = $label.' "'.$raw.'" bukan angka yang valid.';
                    $numbers[$key] = 0.0;
                } elseif ($value > 99999999999) {
                    $errors[] = $label.' terlalu besar.';
                    $numbers[$key] = 0.0;
                } else {
                    $numbers[$key] = $value;
                }
            }
            $trackRaw = mb_strtolower(trim($cells['lacak_stok'] ?? ''));
            $track = ! in_array($trackRaw, ['tidak', 'no', 'n', '0', 'false', 'jasa'], true);
            if ($trackRaw !== '' && ! in_array($trackRaw, ['ya', 'yes', 'y', '1', 'true', 'tidak', 'no', 'n', '0', 'false', 'jasa'], true)) {
                $errors[] = 'Kolom lacak_stok diisi "ya" atau "tidak".';
            }
            if (! $track && $numbers['stok_awal'] > 0) {
                $notes[] = 'Stok awal diabaikan karena stok tidak dilacak.';
            }

            $result[] = ['line' => $row['line'], 'errors' => $errors, 'notes' => $notes, 'data' => [
                'name' => $name, 'sku' => $sku, 'category_name' => $categoryName, 'category_id' => $categoryId, 'unit_id' => $unit->id ?? null,
                'unit_label' => $unit ? ($unit->symbol ?: $unit->name) : ($cells['satuan'] ?? ''), 'price' => $numbers['harga_jual'], 'cost_price' => $numbers['harga_beli'],
                'initial_stock' => $track ? $numbers['stok_awal'] : 0.0, 'min_stock' => $numbers['stok_minimum'], 'barcode' => $barcode, 'track_stock' => $track,
            ]];
        }

        return $result;
    }

    /**
     * Simpan baris valid. Dipanggil dalam satu transaksi oleh pemanggil, sehingga kegagalan di tengah tidak meninggalkan data setengah jadi.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{created: int, categories_created: int}
     */
    public static function commit(object $tenant, object $outlet, array $rows): array
    {
        $now = now();
        $categories = DB::table('product_categories')->where('tenant_id', $tenant->id)->whereNull('deleted_at')->pluck('id', 'name')->mapWithKeys(fn ($id, $name) => [mb_strtolower($name) => $id])->all();
        $nextSort = (int) DB::table('product_categories')->where('tenant_id', $tenant->id)->max('sort_order');
        $categoriesCreated = 0;
        foreach ($rows as $row) {
            $data = $row['data'];
            $sku = $data['sku'] !== '' ? $data['sku'] : 'SKU-'.Str::upper(Str::random(8));
            if (DB::table('products')->where('tenant_id', $tenant->id)->where('sku', $sku)->exists()) {
                throw ValidationException::withMessages(['import' => 'Import dibatalkan: SKU "'.$sku.'" baru saja dipakai produk lain. Tidak ada data yang disimpan.']);
            }
            if ($data['barcode'] !== '' && DB::table('product_barcodes')->where('tenant_id', $tenant->id)->where('barcode', $data['barcode'])->exists()) {
                throw ValidationException::withMessages(['import' => 'Import dibatalkan: barcode "'.$data['barcode'].'" baru saja dipakai produk lain. Tidak ada data yang disimpan.']);
            }
            $categoryId = $data['category_id'];
            if (! $categoryId && $data['category_name'] !== '') {
                $categoryId = $categories[mb_strtolower($data['category_name'])] ?? null;
                if (! $categoryId) {
                    $categoryId = (string) Str::uuid();
                    $nextSort += 10;
                    DB::table('product_categories')->insert(['id' => $categoryId, 'tenant_id' => $tenant->id, 'parent_id' => null, 'name' => $data['category_name'], 'sort_order' => $nextSort,
                        'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
                    $categories[mb_strtolower($data['category_name'])] = $categoryId;
                    $categoriesCreated++;
                }
            }
            self::createProduct($tenant, $outlet, $data + ['resolved_sku' => $sku, 'resolved_category_id' => $categoryId], $now);
        }

        return ['created' => count($rows), 'categories_created' => $categoriesCreated];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function createProduct(object $tenant, object $outlet, array $data, $now): void
    {
        $productId = (string) Str::uuid();
        $variantId = (string) Str::uuid();
        $trackStock = (bool) $data['track_stock'];
        $cost = (float) $data['cost_price'];
        DB::table('products')->insert(['id' => $productId, 'tenant_id' => $tenant->id, 'category_id' => $data['resolved_category_id'], 'base_unit_id' => $data['unit_id'], 'sku' => $data['resolved_sku'],
            'name' => $data['name'], 'product_type' => $trackStock ? 'stocked' : 'non_stock', 'track_stock' => $trackStock, 'show_in_product_stock' => true, 'allow_negative_stock' => false,
            'is_weighed' => false, 'is_serialized' => false, 'min_stock' => $data['min_stock'], 'is_favorite' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('product_variants')->insert(['id' => $variantId, 'tenant_id' => $tenant->id, 'product_id' => $productId, 'name' => 'Default', 'sku' => $data['resolved_sku'],
            'cost_price' => $cost, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('product_prices')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'product_variant_id' => $variantId, 'outlet_id' => $outlet->id, 'unit_id' => $data['unit_id'],
            'price_type' => 'retail', 'price' => $data['price'], 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        if ($data['barcode'] !== '') {
            DB::table('product_barcodes')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'product_variant_id' => $variantId, 'unit_id' => $data['unit_id'],
                'barcode' => $data['barcode'], 'type' => 'internal', 'is_primary' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
        $opening = $trackStock ? (float) $data['initial_stock'] : 0.0;
        DB::table('stock_balances')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'product_variant_id' => $variantId, 'quantity_on_hand' => $opening,
            'inventory_value' => $opening * $cost, 'average_cost' => $cost, 'version' => 0, 'created_at' => $now, 'updated_at' => $now]);
        if ($opening > 0) {
            DB::table('stock_movements')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'product_variant_id' => $variantId, 'occurred_at' => $now,
                'movement_type' => 'opening', 'quantity_delta' => $opening, 'unit_cost' => $cost, 'value_delta' => $opening * $cost, 'source_type' => 'product_opening', 'source_id' => $productId,
                'idempotency_key' => 'opening:'.$variantId, 'created_by_user_id' => auth()->id(), 'reason' => 'Stok awal produk (import)', 'created_at' => $now, 'updated_at' => $now]);
        }
        $openingValue = round($opening * $cost, 2);
        if ($openingValue <= 0) {
            return;
        }
        $inventoryAccount = DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', '1100')->first();
        $equityAccount = DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', '3010')->first();
        if (! $equityAccount) {
            $equityId = (string) Str::uuid();
            DB::table('chart_of_accounts')->insert(['id' => $equityId, 'tenant_id' => $tenant->id, 'code' => '3010', 'name' => 'Modal Pemilik', 'account_type' => 'equity', 'normal_balance' => 'credit',
                'is_system' => true, 'allow_manual_posting' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            $equityAccount = (object) ['id' => $equityId];
        }
        if (! $inventoryAccount) {
            return;
        }
        $entryId = (string) Str::uuid();
        DB::table('journal_entries')->insert(['id' => $entryId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'entry_number' => 'OPN-'.Str::upper(Str::random(8)), 'entry_date' => $now->toDateString(),
            'status' => 'posted', 'description' => 'Stok awal '.$data['name'], 'source_type' => 'product_opening', 'source_id' => $productId, 'idempotency_key' => 'opening:'.$variantId.':journal',
            'posted_at' => $now, 'posted_by_user_id' => auth()->id(), 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);
        foreach ([[$inventoryAccount->id, $openingValue, 0], [$equityAccount->id, 0, $openingValue]] as [$accountId, $debit, $credit]) {
            DB::table('journal_lines')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'journal_entry_id' => $entryId, 'account_id' => $accountId, 'product_variant_id' => $variantId,
                'description' => 'Stok awal '.$data['name'], 'debit' => $debit, 'credit' => $credit, 'created_at' => $now, 'updated_at' => $now]);
        }
    }
}
