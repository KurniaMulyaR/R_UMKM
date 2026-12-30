<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PublicCatalog
{
    public const RESERVED_SLUGS = ['admin', 'api', 'login', 'logout', 'setup', 'platform', 'toko', 'dashboard', 'webhooks', 'support', 'up'];

    /**
     * @return array{enabled: bool, tagline: string, about: string, whatsapp: string, address: string, hours: string}
     */
    public static function settings(object $tenant): array
    {
        $settings = json_decode((string) $tenant->settings, true) ?: [];

        return [
            'enabled' => (bool) ($settings['catalog_enabled'] ?? false),
            'tagline' => (string) ($settings['catalog_tagline'] ?? ''),
            'about' => (string) ($settings['catalog_about'] ?? ''),
            'whatsapp' => (string) ($settings['catalog_whatsapp'] ?? ''),
            'address' => (string) ($settings['catalog_address'] ?? ''),
            'hours' => (string) ($settings['catalog_hours'] ?? ''),
        ];
    }

    public static function normalizeWhatsapp(?string $raw): string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw) ?? '';
        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        } elseif (str_starts_with($digits, '8')) {
            $digits = '62'.$digits;
        }

        return $digits;
    }

    /**
     * Public-safe product rows: no cost, no stock numbers, only what a visitor may see.
     *
     * @return Collection<int, object>
     */
    public static function products(object $tenant, ?string $search = null, ?string $categoryId = null, ?string $productId = null): Collection
    {
        $now = now($tenant->timezone);
        $rows = DB::table('products')
            ->join('product_variants', 'product_variants.product_id', '=', 'products.id')
            ->join('product_prices', function ($join) use ($tenant, $now) {
                $join->on('product_prices.product_variant_id', '=', 'product_variants.id')->on('product_prices.unit_id', '=', 'products.base_unit_id')
                    ->where('product_prices.tenant_id', $tenant->id)->where('product_prices.price_type', 'retail')->where('product_prices.is_active', true)
                    ->where(fn ($q) => $q->whereNull('product_prices.valid_from')->orWhere('product_prices.valid_from', '<=', $now))
                    ->where(fn ($q) => $q->whereNull('product_prices.valid_until')->orWhere('product_prices.valid_until', '>=', $now));
            })
            ->leftJoin('product_categories', 'product_categories.id', '=', 'products.category_id')
            ->leftJoin('units', 'units.id', '=', 'products.base_unit_id')
            ->where('products.tenant_id', $tenant->id)->where('products.is_active', true)->where('products.show_in_catalog', true)->whereNull('products.deleted_at')
            ->where('product_variants.is_active', true)
            ->when($productId, fn ($q) => $q->where('products.id', $productId))
            ->when($categoryId, fn ($q) => $q->where('products.category_id', $categoryId))
            ->when($search, fn ($q) => $q->where('products.name', 'like', '%'.$search.'%'))
            ->select('products.id', 'products.name', 'products.description', 'products.image_path', 'products.track_stock', 'products.category_id', 'product_categories.name as category_name',
                'units.symbol as unit_symbol', 'product_variants.id as variant_id', 'product_prices.price')
            ->orderBy('products.name')->get();

        $variantIds = $rows->pluck('variant_id')->unique()->all();
        $stock = $variantIds ? DB::table('stock_balances')->where('tenant_id', $tenant->id)->whereIn('product_variant_id', $variantIds)
            ->selectRaw('product_variant_id, sum(quantity_on_hand) as qty')->groupBy('product_variant_id')->pluck('qty', 'product_variant_id') : collect();

        return $rows->groupBy('id')->map(function (Collection $group) use ($stock) {
            $first = $group->first();
            $prices = $group->pluck('price')->map(fn ($p) => (float) $p);
            $available = ! $first->track_stock || $group->contains(fn ($row) => (float) ($stock[$row->variant_id] ?? 0) > 0);

            return (object) [
                'id' => $first->id, 'name' => $first->name, 'description' => $first->description, 'category_id' => $first->category_id,
                'has_image' => $first->image_path !== null, 'category_name' => $first->category_name, 'unit_symbol' => $first->unit_symbol, 'price' => $prices->min(),
                'has_price_range' => $prices->min() !== $prices->max(), 'available' => $available,
            ];
        })->values();
    }
}
