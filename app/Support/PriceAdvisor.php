<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Saran harga jual dari modal terbaru dan target margin. Hanya saran: harga diubah pengguna sendiri di halaman produk.
 * Menu resep tidak ikut karena modalnya dihitung dari bahan; barang tanpa modal dilaporkan terpisah.
 */
class PriceAdvisor
{
    /**
     * @return array{suggestions: list<array<string, mixed>>, missing_cost: list<array{product_id: string, name: string, price: float}>}
     */
    public static function suggestions(object $tenant, string $outletId, float $targetMarginPercent = 20, int $windowDays = 30): array
    {
        $target = max(1.0, min($targetMarginPercent, 80.0));
        $windowDays = max(7, min($windowDays, 90));
        $today = Carbon::now($tenant->timezone)->startOfDay();
        $from = $today->copy()->subDays($windowDays - 1)->toDateString();

        $variants = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->leftJoin('stock_balances', function ($join) use ($outletId) {
                $join->on('stock_balances.product_variant_id', '=', 'product_variants.id')->where('stock_balances.outlet_id', '=', $outletId);
            })->where('products.tenant_id', $tenant->id)->where('products.is_active', true)->where('product_variants.is_active', true)->whereNull('products.deleted_at')->where('products.product_type', '!=', 'menu')
            ->get(['product_variants.id', 'product_variants.cost_price', 'products.id as product_id', 'products.name', 'stock_balances.average_cost']);
        if ($variants->isEmpty()) {
            return ['suggestions' => [], 'missing_cost' => []];
        }
        $ids = $variants->pluck('id')->all();
        $prices = DB::table('product_prices')->where('tenant_id', $tenant->id)->whereIn('product_variant_id', $ids)->where('price_type', 'retail')->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('outlet_id')->orWhere('outlet_id', $outletId))->orderByRaw('outlet_id IS NULL')->orderByDesc('created_at')->get(['product_variant_id', 'price'])->unique('product_variant_id')->keyBy('product_variant_id');
        $lastCost = DB::table('purchase_order_items')->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')->where('purchase_orders.tenant_id', $tenant->id)->where('purchase_orders.status', '!=', 'cancelled')
            ->whereIn('purchase_order_items.product_variant_id', $ids)->orderByDesc('purchase_orders.created_at')->get(['purchase_order_items.product_variant_id as id', 'purchase_order_items.unit_cost'])->unique('id')->keyBy('id');
        $sold = DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')->where('sales.tenant_id', $tenant->id)->where('sales.outlet_id', $outletId)->where('sales.status', 'completed')->where('sale_items.line_type', 'product')
            ->whereDate('sales.sold_at', '>=', $from)->whereDate('sales.sold_at', '<=', $today->toDateString())->whereIn('sale_items.product_variant_id', $ids)
            ->groupBy('sale_items.product_variant_id')->selectRaw('sale_items.product_variant_id as id, SUM(sale_items.base_quantity) as qty')->pluck('qty', 'id');

        $suggestions = [];
        $missing = [];
        foreach ($variants as $variant) {
            $price = (float) ($prices[$variant->id]->price ?? 0);
            if ($price <= 0) {
                continue;
            }
            $fresh = $lastCost[$variant->id]->unit_cost ?? null;
            $cost = $fresh !== null ? (float) $fresh : ((float) ($variant->average_cost ?? 0) > 0 ? (float) $variant->average_cost : (float) $variant->cost_price);
            if ($cost <= 0) {
                $missing[] = ['product_id' => $variant->product_id, 'name' => $variant->name, 'price' => $price];

                continue;
            }
            $margin = ($price - $cost) / $price * 100;
            if ($margin >= $target) {
                continue;
            }
            $suggested = self::roundUp($cost / (1 - $target / 100));
            $units = (float) ($sold[$variant->id] ?? 0);
            $suggestions[] = ['product_id' => $variant->product_id, 'name' => $variant->name, 'price' => $price, 'cost' => round($cost, 2), 'cost_source' => $fresh !== null ? 'pembelian terakhir' : 'modal produk',
                'margin_percent' => round($margin, 1), 'suggested_price' => $suggested, 'units_sold' => round($units, 2), 'extra_profit_if_same_volume' => round(($suggested - $price) * $units, 2),
                'below_cost' => $price < $cost, 'url' => route('products.edit', $variant->product_id)];
        }
        usort($suggestions, fn (array $a, array $b) => [$b['below_cost'], $b['extra_profit_if_same_volume'], $a['name']] <=> [$a['below_cost'], $a['extra_profit_if_same_volume'], $b['name']]);

        return ['suggestions' => $suggestions, 'missing_cost' => array_slice($missing, 0, 20)];
    }

    /** Pembulatan ke atas supaya harga tetap enak dipakai: kelipatan 100 (di bawah 5 ribu), 500 (di bawah 50 ribu), atau 1.000. */
    public static function roundUp(float $price): float
    {
        $step = $price < 5000 ? 100 : ($price < 50000 ? 500 : 1000);

        return (float) (ceil(round($price / $step, 6)) * $step);
    }
}
