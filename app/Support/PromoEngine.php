<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PromoEngine
{
    /**
     * Apply the best active promotion to every line. Quantities and prices are in the sold unit.
     *
     * @param  list<array{product_id: string, category_id: ?string, quantity: float, price: float}>  $lines
     * @return array{lines: array<int, array{amount: float, promo_id: ?string, name: ?string}>, total: float, skipped: list<string>}
     */
    public static function apply(object $tenant, array $lines, bool $hasManualDiscount): array
    {
        $promos = self::activePromotions($tenant);
        $result = [];
        $total = 0.0;
        $skipped = [];
        foreach ($lines as $index => $line) {
            $lineTotal = round($line['quantity'] * $line['price'], 2);
            $best = ['amount' => 0.0, 'promo_id' => null, 'name' => null];
            foreach ($promos as $promo) {
                if (! self::matches($promo, $line)) {
                    continue;
                }
                $amount = min($lineTotal, self::amountFor($promo, $line, $lineTotal));
                if ($amount <= 0) {
                    continue;
                }
                if ($hasManualDiscount && ! $promo->is_stackable) {
                    $skipped[$promo->id] = $promo->name;

                    continue;
                }
                if ($amount > $best['amount']) {
                    $best = ['amount' => round($amount, 2), 'promo_id' => $promo->id, 'name' => $promo->name];
                }
            }
            $result[$index] = $best;
            $total += $best['amount'];
        }

        return ['lines' => $result, 'total' => round($total, 2), 'skipped' => array_values($skipped)];
    }

    /**
     * @return Collection<int, object>
     */
    public static function activePromotions(object $tenant): Collection
    {
        $today = now($tenant->timezone)->toDateString();

        return DB::table('promotions')->where('tenant_id', $tenant->id)->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $today))
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))
            ->get()->map(function ($promo) {
                $promo->tier_list = collect(json_decode((string) $promo->tiers, true) ?: [])->sortByDesc('min_quantity')->values()->all();

                return $promo;
            });
    }

    /**
     * @param  array{product_id: string, category_id: ?string, quantity: float, price: float}  $line
     */
    private static function matches(object $promo, array $line): bool
    {
        return match ($promo->scope_type) {
            'product' => $promo->scope_id === $line['product_id'],
            'category' => $promo->scope_id !== null && $promo->scope_id === $line['category_id'],
            default => true,
        };
    }

    /**
     * @param  array{product_id: string, category_id: ?string, quantity: float, price: float}  $line
     */
    private static function amountFor(object $promo, array $line, float $lineTotal): float
    {
        if ($promo->type === 'discount') {
            $value = (float) $promo->discount_value;

            return $promo->discount_kind === 'percent' ? round($lineTotal * min($value, 100) / 100, 2) : round($value * $line['quantity'], 2);
        }
        if ($promo->type === 'tier') {
            foreach ($promo->tier_list as $tier) {
                if ($line['quantity'] + 0.00001 >= (float) $tier['min_quantity']) {
                    return max(0.0, round(($line['price'] - (float) $tier['price']) * $line['quantity'], 2));
                }
            }

            return 0.0;
        }
        if ($promo->type === 'bogo') {
            $group = (int) $promo->buy_quantity + (int) $promo->free_quantity;
            if ($group <= 0) {
                return 0.0;
            }
            $freeUnits = (int) floor(($line['quantity'] + 0.00001) / $group) * (int) $promo->free_quantity;

            return round($freeUnits * $line['price'], 2);
        }

        return 0.0;
    }

    /**
     * Count sellable items whose effective price under the promo would fall below cost.
     *
     * @param  array<string, mixed>  $promo
     */
    public static function belowCostCount(string $tenantId, array $promo): int
    {
        $variants = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->join('product_prices', function ($join) use ($tenantId) {
                $join->on('product_prices.product_variant_id', '=', 'product_variants.id')->on('product_prices.unit_id', '=', 'products.base_unit_id')
                    ->where('product_prices.tenant_id', $tenantId)->where('product_prices.price_type', 'retail')->where('product_prices.is_active', true);
            })
            ->where('products.tenant_id', $tenantId)->where('products.is_active', true)->whereNull('products.deleted_at')
            ->when($promo['scope_type'] === 'product', fn ($q) => $q->where('products.id', $promo['scope_id']))
            ->when($promo['scope_type'] === 'category', fn ($q) => $q->where('products.category_id', $promo['scope_id']))
            ->limit(500)->get(['product_prices.price', 'product_variants.cost_price']);

        return $variants->filter(function ($row) use ($promo) {
            $price = (float) $row->price;
            $cost = (float) ($row->cost_price ?? 0);
            if ($cost <= 0) {
                return false;
            }
            $effective = match ($promo['type']) {
                'discount' => $promo['discount_kind'] === 'percent' ? $price * (1 - min((float) $promo['discount_value'], 100) / 100) : $price - (float) $promo['discount_value'],
                'tier' => collect($promo['tiers'] ?? [])->map(fn ($t) => (float) $t['price'])->min() ?? $price,
                'bogo' => ((int) $promo['buy_quantity'] + (int) $promo['free_quantity']) > 0 ? $price * (int) $promo['buy_quantity'] / ((int) $promo['buy_quantity'] + (int) $promo['free_quantity']) : $price,
                default => $price,
            };

            return $effective < $cost;
        })->count();
    }
}
