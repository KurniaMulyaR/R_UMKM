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
    public static function suggestions(object $tenant, string $outletId, int $coverDays = 14, int $leadDays = 3, int $windowDays = 28): array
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
            ->get(['product_variants.id', 'product_variants.name as variant_name', 'product_variants.sku', 'product_variants.cost_price', 'product_variants.created_at', 'products.name as product_name', 'products.min_stock',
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
        $lastPurchase = DB::table('purchase_order_items')->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')->join('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')
            ->where('purchase_orders.tenant_id', $tenant->id)->where('purchase_orders.status', '!=', 'cancelled')->where('suppliers.is_active', true)->whereNull('suppliers.deleted_at')->whereIn('purchase_order_items.product_variant_id', $ids)
            ->orderByDesc('purchase_orders.created_at')->get(['purchase_order_items.product_variant_id as id', 'purchase_order_items.unit_cost', 'suppliers.id as supplier_id', 'suppliers.name as supplier_name'])->unique('id')->keyBy('id');

        $rows = [];
        foreach ($variants as $variant) {
            $onHand = (float) ($variant->quantity_on_hand ?? 0);
            $open = max(0.0, (float) ($incoming[$variant->id] ?? 0));
            $minStock = (float) ($variant->min_stock ?? 0);
            $observedDays = max(7, min($windowDays, (int) abs($today->diffInDays(Carbon::parse($variant->created_at, $tenant->timezone)->startOfDay())) + 1));
            $rate = ((float) ($sold[$variant->id] ?? 0)) / $observedDays;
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
            $last = $lastPurchase[$variant->id] ?? null;
            $unitCost = $last !== null ? (float) $last->unit_cost : (float) $variant->cost_price;
            $daysLeft = $rate > 0 ? round($onHand / $rate, 1) : null;
            $name = $variant->product_name.($variant->variant_name && $variant->variant_name !== 'Default' ? ' — '.$variant->variant_name : '');
            $rows[] = ['variant_id' => $variant->id, 'name' => $name, 'sku' => $variant->sku, 'unit' => $variant->symbol, 'precision' => $precision, 'on_hand' => round($onHand, 4), 'incoming' => round($open, 4), 'min_stock' => round($minStock, 4),
                'daily_rate' => round($rate, 3), 'days_left' => $daysLeft, 'urgent' => $onHand <= 0 || ($daysLeft !== null && $daysLeft <= $leadDays), 'quantity' => $quantity, 'unit_cost' => round($unitCost, 2), 'line_total' => round($quantity * $unitCost, 2),
                'supplier_id' => $last?->supplier_id, 'supplier_name' => $last?->supplier_name, 'reason' => self::reason($onHand, $open, $minStock, $rate, $daysLeft, $windowDays)];
        }
        usort($rows, fn (array $a, array $b) => [$b['urgent'], $a['days_left'] ?? INF, $a['name']] <=> [$a['urgent'], $b['days_left'] ?? INF, $b['name']]);

        return $rows;
    }

    private static function reason(float $onHand, float $open, float $minStock, float $rate, ?float $daysLeft, int $windowDays): string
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

        return implode(', ', $parts);
    }
}
