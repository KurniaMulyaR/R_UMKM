<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Aturan dine-in yang dipakai bersama: harga menu, validasi modifier, dan penomoran.
 */
class DineIn
{
    public const ITEM_STATUSES = ['draft' => 'Belum dikirim', 'sent' => 'Terkirim', 'preparing' => 'Diproses', 'ready' => 'Siap saji', 'served' => 'Disajikan', 'cancelled' => 'Dibatalkan'];

    public static function retailPrice(string $tenantId, string $outletId, string $variantId, string $unitId, $now): ?float
    {
        $price = DB::table('product_prices')->where('tenant_id', $tenantId)->where('product_variant_id', $variantId)->where('unit_id', $unitId)->where('price_type', 'retail')->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $now))
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $now))
            ->where(fn ($q) => $q->whereNull('outlet_id')->orWhere('outlet_id', $outletId))
            ->orderByRaw('outlet_id = ? desc', [$outletId])->first();

        return $price ? (float) $price->price : null;
    }

    /**
     * Memeriksa pilihan modifier terhadap grup yang terpasang di produk (jumlah minimal dan maksimal per grup).
     *
     * @param  array<int, string>  $modifierIds
     * @return array{modifiers: array<int, array{id: string, name: string, price_delta: float}>, extra_usage: array<int, array{variant_id: string, quantity: float}>, delta: float}
     */
    public static function resolveModifiers(string $tenantId, string $productId, array $modifierIds): array
    {
        $groups = DB::table('product_modifier_groups')->join('modifier_groups', 'modifier_groups.id', '=', 'product_modifier_groups.modifier_group_id')
            ->where('product_modifier_groups.tenant_id', $tenantId)->where('product_modifier_groups.product_id', $productId)->where('modifier_groups.is_active', true)
            ->get(['modifier_groups.id', 'modifier_groups.name', 'modifier_groups.min_select', 'modifier_groups.max_select']);
        $chosen = $modifierIds === [] ? collect() : DB::table('modifiers')->where('tenant_id', $tenantId)->where('is_active', true)->whereIn('id', array_unique($modifierIds))->get();
        if ($chosen->count() !== count(array_unique($modifierIds)) || $chosen->contains(fn ($modifier) => ! $groups->contains('id', $modifier->modifier_group_id))) {
            throw ValidationException::withMessages(['modifier_ids' => 'Pilihan modifier tidak sesuai dengan menu ini.']);
        }
        foreach ($groups as $group) {
            $count = $chosen->where('modifier_group_id', $group->id)->count();
            if ($count < (int) $group->min_select) {
                throw ValidationException::withMessages(['modifier_ids' => 'Pilih minimal '.$group->min_select.' untuk '.$group->name.'.']);
            }
            if ((int) $group->max_select > 0 && $count > (int) $group->max_select) {
                throw ValidationException::withMessages(['modifier_ids' => 'Pilih maksimal '.$group->max_select.' untuk '.$group->name.'.']);
            }
        }
        $extra = [];
        foreach ($chosen as $modifier) {
            if ($modifier->ingredient_variant_id && (float) $modifier->ingredient_quantity > 0) {
                $extra[] = ['variant_id' => $modifier->ingredient_variant_id, 'quantity' => (float) $modifier->ingredient_quantity];
            }
        }

        return [
            'modifiers' => $chosen->map(fn ($modifier) => ['id' => $modifier->id, 'name' => $modifier->name, 'price_delta' => (float) $modifier->price_delta])->values()->all(),
            'extra_usage' => $extra, 'delta' => round((float) $chosen->sum('price_delta'), 2),
        ];
    }

    public static function nextNumber(string $tenantId, string $outletId, string $type, string $prefix, string $periodKey, $now, int $padding = 5): string
    {
        $scope = ['tenant_id' => $tenantId, 'outlet_id' => $outletId, 'document_type' => $type, 'period_key' => $periodKey];
        $counter = DB::table('document_counters')->where($scope)->lockForUpdate()->first();
        if (! $counter) {
            DB::table('document_counters')->insert($scope + ['id' => (string) Str::uuid(), 'prefix' => $prefix, 'next_number' => 1, 'padding' => $padding, 'created_at' => $now, 'updated_at' => $now]);
            $counter = DB::table('document_counters')->where($scope)->lockForUpdate()->first();
        }
        DB::table('document_counters')->where('id', $counter->id)->update(['next_number' => $counter->next_number + 1, 'updated_at' => $now]);

        return $counter->prefix.'-'.str_pad((string) $counter->next_number, $counter->padding, '0', STR_PAD_LEFT);
    }

    /**
     * Item yang masih harus dibayar: bukan draft, tidak dibatalkan, belum punya penjualan.
     */
    public static function payableItems(string $orderId)
    {
        return DB::table('dine_order_items')->where('dine_order_id', $orderId)->whereNotIn('status', ['draft', 'cancelled'])->whereNull('sale_id')->orderBy('created_at')->get();
    }
}
