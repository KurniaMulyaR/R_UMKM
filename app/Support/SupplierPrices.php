<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Harga beli per pemasok per produk, dihitung dari riwayat PO yang sudah disetujui (draf dan batal tidak dihitung).
 */
class SupplierPrices
{
    private const COUNTED_STATUSES = ['ordered', 'partially_received', 'received'];

    /**
     * @param  list<string>|null  $variantIds  null berarti semua produk usaha ini
     * @return Collection<int, object{variant_id: string, supplier_id: string, supplier_name: string, last_cost: float, last_at: string, order_count: int, lowest_cost: float}>
     */
    public static function forVariants(string $tenantId, ?array $variantIds): Collection
    {
        if ($variantIds !== null && $variantIds === []) {
            return collect();
        }
        $rows = DB::table('purchase_order_items')->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')->join('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')
            ->where('purchase_orders.tenant_id', $tenantId)->whereIn('purchase_orders.status', self::COUNTED_STATUSES)->when($variantIds !== null, fn ($query) => $query->whereIn('purchase_order_items.product_variant_id', $variantIds))
            ->orderByDesc('purchase_orders.created_at')
            ->get(['purchase_order_items.product_variant_id as variant_id', 'purchase_order_items.unit_cost', 'purchase_orders.created_at', 'suppliers.id as supplier_id', 'suppliers.name as supplier_name']);

        return $rows->groupBy(fn ($row) => $row->variant_id.'|'.$row->supplier_id)->map(function (Collection $group) {
            $latest = $group->first();

            return (object) ['variant_id' => $latest->variant_id, 'supplier_id' => $latest->supplier_id, 'supplier_name' => $latest->supplier_name, 'last_cost' => (float) $latest->unit_cost,
                'last_at' => (string) $latest->created_at, 'order_count' => $group->count(), 'lowest_cost' => (float) $group->min('unit_cost')];
        })->values();
    }

    /**
     * Harga terakhir per pemasok untuk form PO: supplier_id => [variant_id => harga].
     *
     * @return array<string, array<string, float>>
     */
    public static function lastCostMap(string $tenantId): array
    {
        $map = [];
        foreach (self::forVariants($tenantId, null) as $row) {
            $map[$row->supplier_id][$row->variant_id] = $row->last_cost;
        }

        return $map;
    }

    /** Catatan bila harga baru berbeda 5% atau lebih dari harga terakhir pemasok yang sama; null bila sama atau belum ada riwayat. */
    public static function changeNote(?float $lastCost, float $newCost): ?string
    {
        if ($lastCost === null || $lastCost <= 0 || $newCost <= 0) {
            return null;
        }
        $change = ($newCost - $lastCost) / $lastCost * 100;
        if (abs($change) < 5) {
            return null;
        }

        return 'Harga terakhir dari pemasok ini Rp '.number_format($lastCost, 0, ',', '.').' ('.($change > 0 ? 'naik ' : 'turun ').number_format(abs($change), 0, ',', '.').'%).';
    }
}
