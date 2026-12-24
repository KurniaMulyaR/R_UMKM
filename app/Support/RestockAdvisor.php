<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Rekomendasi restock memakai aturan titik pesan ulang: pesan saat stok (ditambah barang yang sudah dipesan)
 * turun ke batas minimum + kebutuhan selama waktu kirim, lalu isi sampai kebutuhan masa cakupan terpenuhi.
 * Semua angka dihitung kode dari penjualan sendiri; tidak ada yang berubah sebelum pengguna membuat draf PO.
 */
class RestockAdvisor
{
    public const OPEN_PO_STATUSES = ['draft', 'ordered', 'partially_received'];

    /**
     * @return list<array<string, mixed>>
     */
    public static function suggestions(object $tenant, string $outletId, int $coverDays = 14, int $leadDays = 3, int $windowDays = 28, bool $seasonal = true): array
    {
        $coverDays = max(1, min($coverDays, 60));
        $leadDays = max(0, min($leadDays, 30));
        $windowDays = max(7, min($windowDays, 90));
        $today = Carbon::now($tenant->timezone)->startOfDay();
        $from = $today->copy()->subDays($windowDays - 1)->toDateString();

        $variants = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->join('units', 'units.id', '=', 'products.base_unit_id')
            ->leftJoin('stock_balances', function ($join) use ($outletId) {
                $join->on('stock_balances.product_variant_id', '=', 'product_variants.id')->where('stock_balances.outlet_id', '=', $outletId);
            })->where('products.tenant_id', $tenant->id)->where('products.is_active', true)->where('products.track_stock', true)->where('product_variants.is_active', true)->whereNull('products.deleted_at')
            ->get(['product_variants.id', 'product_variants.name as variant_name', 'product_variants.sku', 'product_variants.cost_price', 'product_variants.created_at', 'products.name as product_name', 'products.min_stock', 'products.primary_supplier_id', 'products.purchase_pack_size',
                'units.precision', 'units.symbol', 'stock_balances.quantity_on_hand']);
        if ($variants->isEmpty()) {
            return [];
        }
        $ids = $variants->pluck('id')->all();
        $sold = DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')->where('sales.tenant_id', $tenant->id)->where('sales.outlet_id', $outletId)->where('sales.status', 'completed')
            ->where('sale_items.line_type', 'product')->whereDate('sales.sold_at', '>=', $from)->whereDate('sales.sold_at', '<=', $today->toDateString())->whereIn('sale_items.product_variant_id', $ids)
            ->groupBy('sale_items.product_variant_id')->selectRaw('sale_items.product_variant_id as id, SUM(sale_items.base_quantity) as qty')->pluck('qty', 'id');
        $incoming = DB::table('purchase_order_items')->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')->where('purchase_orders.tenant_id', $tenant->id)->where('purchase_orders.outlet_id', $outletId)
            ->whereIn('purchase_orders.status', self::OPEN_PO_STATUSES)->whereIn('purchase_order_items.product_variant_id', $ids)
            ->groupBy('purchase_order_items.product_variant_id')->selectRaw('purchase_order_items.product_variant_id as id, SUM(purchase_order_items.ordered_quantity - purchase_order_items.received_quantity) as qty')->pluck('qty', 'id');
        $upcomingDays = $coverDays + $leadDays;
        $lastYear = $seasonal ? self::lastYearSales($tenant->id, $outletId, $ids, $today, $upcomingDays, $windowDays) : [];
        $primarySuppliers = DB::table('suppliers')->where('tenant_id', $tenant->id)->where('is_active', true)->whereNull('deleted_at')->whereIn('id', $variants->pluck('primary_supplier_id')->filter()->unique()->all())->pluck('name', 'id');
        $purchases = DB::table('purchase_order_items')->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')->join('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')
            ->where('purchase_orders.tenant_id', $tenant->id)->whereIn('purchase_orders.status', SupplierPrices::COUNTED_STATUSES)->where('suppliers.is_active', true)->whereNull('suppliers.deleted_at')->whereIn('purchase_order_items.product_variant_id', $ids)
            ->orderByDesc('purchase_orders.created_at')->get(['purchase_order_items.product_variant_id as id', 'purchase_order_items.unit_cost', 'suppliers.id as supplier_id', 'suppliers.name as supplier_name']);
        $lastPurchase = $purchases->unique('id')->keyBy('id');
        $lastFromSupplier = $purchases->unique(fn ($row) => $row->id.'|'.$row->supplier_id)->keyBy(fn ($row) => $row->id.'|'.$row->supplier_id);
        $offersByVariant = $lastFromSupplier->groupBy('id');

        $rows = [];
        foreach ($variants as $variant) {
            $onHand = (float) ($variant->quantity_on_hand ?? 0);
            $open = max(0.0, (float) ($incoming[$variant->id] ?? 0));
            $minStock = (float) ($variant->min_stock ?? 0);
            $observedDays = max(7, min($windowDays, (int) abs($today->diffInDays(Carbon::parse($variant->created_at, $tenant->timezone)->startOfDay())) + 1));
            $baseRate = ((float) ($sold[$variant->id] ?? 0)) / $observedDays;
            $seasonFactor = $seasonal ? self::seasonalFactor((float) ($lastYear[$variant->id]['upcoming'] ?? 0), (float) ($lastYear[$variant->id]['base'] ?? 0), $upcomingDays, $windowDays) : 1.0;
            $rate = $baseRate * $seasonFactor;
            $available = $onHand + $open;
            $reorderPoint = $rate * $leadDays + $minStock;
            if ($available > $reorderPoint + 0.0001 || ($rate <= 0 && $minStock <= 0)) {
                continue;
            }
            $target = max($rate * ($coverDays + $leadDays), $minStock) + $minStock;
            $precision = (int) $variant->precision;
            $factor = 10 ** $precision;
            $quantity = ceil(round(($target - $available) * $factor, 6)) / $factor;
            if ($quantity <= 0) {
                continue;
            }
            $pack = max(0.0001, (float) ($variant->purchase_pack_size ?? 1));
            if ($pack > 1) {
                $quantity = ceil(round($quantity / $pack, 6)) * $pack;
                $quantity = round($quantity, $precision);
            }
            $primaryName = $variant->primary_supplier_id !== null ? ($primarySuppliers[$variant->primary_supplier_id] ?? null) : null;
            $supplierId = $primaryName !== null ? $variant->primary_supplier_id : ($lastPurchase[$variant->id]->supplier_id ?? null);
            $supplierName = $primaryName ?? ($lastPurchase[$variant->id]->supplier_name ?? null);
            $last = $supplierId !== null ? ($lastFromSupplier[$variant->id.'|'.$supplierId] ?? null) : null;
            $unitCost = $last !== null ? (float) $last->unit_cost : (float) $variant->cost_price;
            $offers = ($offersByVariant[$variant->id] ?? collect())->map(fn ($offer) => ['supplier_id' => $offer->supplier_id, 'supplier_name' => $offer->supplier_name, 'unit_cost' => round((float) $offer->unit_cost, 2)])->sortBy('unit_cost')->values()->all();
            $cheaper = self::cheaperOffer($offers, $supplierId, $unitCost);
            $daysLeft = $rate > 0 ? round($onHand / $rate, 1) : null;
            $name = $variant->product_name.($variant->variant_name && $variant->variant_name !== 'Default' ? ' — '.$variant->variant_name : '');
            $rows[] = ['variant_id' => $variant->id, 'name' => $name, 'sku' => $variant->sku, 'unit' => $variant->symbol, 'precision' => $precision, 'on_hand' => round($onHand, 4), 'incoming' => round($open, 4), 'min_stock' => round($minStock, 4),
                'daily_rate' => round($baseRate, 3), 'season_factor' => $seasonFactor, 'pack_size' => $pack, 'primary_supplier' => $primaryName !== null, 'days_left' => $daysLeft, 'urgent' => $onHand <= 0 || ($daysLeft !== null && $daysLeft <= $leadDays), 'quantity' => $quantity, 'unit_cost' => round($unitCost, 2), 'line_total' => round($quantity * $unitCost, 2),
                'supplier_id' => $supplierId, 'supplier_name' => $supplierName, 'offers' => $offers, 'cheaper' => $cheaper, 'reason' => self::reason($onHand, $open, $minStock, $baseRate, $daysLeft, $windowDays, $seasonFactor, $pack)];
        }
        usort($rows, fn (array $a, array $b) => [$b['urgent'], $a['days_left'] ?? INF, $a['name']] <=> [$a['urgent'], $b['days_left'] ?? INF, $b['name']]);

        return $rows;
    }

    /**
     * Pemasok lain yang harga terakhirnya minimal 3% lebih murah dari harga yang dipakai. Hanya saran: pemasok tidak diganti otomatis.
     *
     * @param  list<array{supplier_id: string, supplier_name: string, unit_cost: float}>  $offers  urut dari termurah
     * @return array{supplier_id: string, supplier_name: string, unit_cost: float, saving_percent: float}|null
     */
    public static function cheaperOffer(array $offers, ?string $chosenSupplierId, float $chosenCost): ?array
    {
        if ($chosenCost <= 0) {
            return null;
        }
        foreach ($offers as $offer) {
            if ($offer['supplier_id'] !== $chosenSupplierId && $offer['unit_cost'] > 0 && $offer['unit_cost'] <= $chosenCost * 0.97) {
                return $offer + ['saving_percent' => round(($chosenCost - $offer['unit_cost']) / $chosenCost * 100, 1)];
            }
        }

        return null;
    }

    /**
     * Faktor musiman: laju jual tahun lalu pada periode yang akan datang dibanding laju jual tahun lalu pada periode
     * pembanding sebelumnya. Dipakai hanya bila ada cukup data tahun lalu (minimal 5 unit di periode pembanding); dibatasi 0,5 sampai 3.
     */
    public static function seasonalFactor(float $upcomingQty, float $baseQty, int $upcomingDays, int $baseDays): float
    {
        if ($baseQty < 5 || $upcomingDays <= 0 || $baseDays <= 0) {
            return 1.0;
        }
        $factor = ($upcomingQty / $upcomingDays) / ($baseQty / $baseDays);

        return round(max(0.5, min(3.0, $factor)), 2);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{upcoming: float, base: float}>
     */
    private static function lastYearSales(string $tenantId, string $outletId, array $ids, Carbon $today, int $upcomingDays, int $windowDays): array
    {
        $anchor = $today->copy()->subDays(365);
        $ranges = ['upcoming' => [$anchor->toDateString(), $anchor->copy()->addDays($upcomingDays - 1)->toDateString()], 'base' => [$anchor->copy()->subDays($windowDays)->toDateString(), $anchor->copy()->subDay()->toDateString()]];
        $result = [];
        foreach ($ranges as $key => [$start, $end]) {
            $rows = DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')->where('sales.tenant_id', $tenantId)->where('sales.outlet_id', $outletId)->where('sales.status', 'completed')->where('sale_items.line_type', 'product')
                ->whereDate('sales.sold_at', '>=', $start)->whereDate('sales.sold_at', '<=', $end)->whereIn('sale_items.product_variant_id', $ids)
                ->groupBy('sale_items.product_variant_id')->selectRaw('sale_items.product_variant_id as id, SUM(sale_items.base_quantity) as qty')->pluck('qty', 'id');
            foreach ($rows as $id => $qty) {
                $result[$id][$key] = (float) $qty;
            }
        }

        return array_map(fn (array $row) => ['upcoming' => $row['upcoming'] ?? 0.0, 'base' => $row['base'] ?? 0.0], $result);
    }

    private static function reason(float $onHand, float $open, float $minStock, float $rate, ?float $daysLeft, int $windowDays, float $seasonFactor, float $pack): string
    {
        $n = fn (float $value): string => rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
        $parts = ['stok '.$n($onHand)];
        if ($open > 0) {
            $parts[] = 'sudah dipesan '.$n($open);
        }
        $parts[] = $rate > 0 ? 'terjual rata-rata '.$n($rate).'/hari ('.$windowDays.' hari terakhir)' : 'belum ada penjualan di '.$windowDays.' hari terakhir';
        if ($daysLeft !== null) {
            $parts[] = 'habis sekitar '.$n($daysLeft).' hari lagi';
        }
        if ($minStock > 0) {
            $parts[] = 'batas minimum '.$n($minStock);
        }
        if (abs($seasonFactor - 1) >= 0.15) {
            $parts[] = 'tahun lalu permintaan periode ini '.($seasonFactor > 1 ? 'naik ' : 'turun ').$n(round(abs($seasonFactor - 1) * 100)).'%';
        }
        if ($pack > 1) {
            $parts[] = 'dibulatkan ke kelipatan isi '.$n($pack);
        }

        return implode(', ', $parts);
    }
}
