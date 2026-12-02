<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Harga per kelompok pelanggan (umum, reseller, anggota, dst). Setiap kelompok punya diskon persen dari harga eceran
 * dan harga khusus per varian yang menimpa diskon tersebut. Kunci harga khusus sama dengan cart_key kasir: "varianId:satuanId" (satuan kosong = satuan dasar).
 */
class GroupPricing
{
    /**
     * @return ?array{group_id: string, name: string, discount_percent: float, overrides: array<string, float>}
     */
    public static function forCustomer(string $tenantId, ?string $customerId): ?array
    {
        if (! $customerId) {
            return null;
        }
        $group = DB::table('customers')->join('customer_groups', 'customer_groups.id', '=', 'customers.customer_group_id')
            ->where('customers.tenant_id', $tenantId)->where('customers.id', $customerId)->first(['customer_groups.id', 'customer_groups.name', 'customer_groups.discount_percent']);
        if (! $group) {
            return null;
        }
        $overrides = [];
        foreach (DB::table('group_prices')->where('tenant_id', $tenantId)->where('customer_group_id', $group->id)->get(['product_variant_id', 'unit_id', 'price']) as $row) {
            $overrides[$row->product_variant_id.':'.($row->unit_id ?? '')] = (float) $row->price;
        }

        return ['group_id' => $group->id, 'name' => $group->name, 'discount_percent' => (float) $group->discount_percent, 'overrides' => $overrides];
    }

    /**
     * @param  ?array{discount_percent: float, overrides: array<string, float>}  $pricing
     */
    public static function apply(?array $pricing, string $variantId, ?string $unitId, float $retailPrice): float
    {
        if (! $pricing) {
            return $retailPrice;
        }
        $key = $variantId.':'.($unitId ?? '');
        if (isset($pricing['overrides'][$key])) {
            return round($pricing['overrides'][$key], 2);
        }

        return $pricing['discount_percent'] > 0 ? round($retailPrice * (100 - $pricing['discount_percent']) / 100, 2) : $retailPrice;
    }
}
