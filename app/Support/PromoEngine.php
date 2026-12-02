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
                if ($promo->type === 'bundle' || ! self::matches($promo, $line)) {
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

        foreach ($promos->where('type', 'bundle') as $promo) {
            if ($hasManualDiscount && ! $promo->is_stackable) {
                if (self::bundleCount($promo, $lines, array_fill(0, count($lines), 0.0)) > 0) {
                    $skipped[$promo->id] = $promo->name;
                }

                continue;
            }
            self::applyBundle($promo, $lines, $result, $bundleTaken);
        }
        $total = round(array_sum(array_column($result, 'amount')), 2);

        return ['lines' => $result, 'total' => $total, 'skipped' => array_values($skipped)];
    }

    /**
     * @param  list<array{product_id: string, category_id: ?string, quantity: float, price: float}>  $lines
     * @param  array<int, float>  $taken
     */
    private static function bundleCount(object $promo, array $lines, array $taken): int
    {
        $count = PHP_INT_MAX;
        foreach ($promo->bundle_list as $component) {
            $available = 0.0;
            foreach ($lines as $index => $line) {
                if ($line['product_id'] === $component['product_id']) {
                    $available += $line['quantity'] - ($taken[$index] ?? 0.0);
                }
            }
            $count = min($count, (int) floor(($available + 0.00001) / max(0.0001, (float) $component['quantity'])));
        }

        return $count === PHP_INT_MAX ? 0 : max(0, $count);
    }

    /**
     * Paket: komponen dari banyak baris dijual dengan harga paket. Dipakai hanya bila potongannya lebih besar daripada promo baris yang digantikan.
     *
     * @param  list<array{product_id: string, category_id: ?string, quantity: float, price: float}>  $lines
     * @param  array<int, array{amount: float, promo_id: ?string, name: ?string}>  $result
     * @param  array<int, float>|null  $taken
     */
    private static function applyBundle(object $promo, array $lines, array &$result, ?array &$taken): void
    {
        $taken ??= array_fill(0, count($lines), 0.0);
        $count = self::bundleCount($promo, $lines, $taken);
        if ($count < 1) {
            return;
        }
        $take = [];
        $value = 0.0;
        foreach ($promo->bundle_list as $component) {
            $need = $count * (float) $component['quantity'];
            foreach ($lines as $index => $line) {
                if ($need <= 0 || $line['product_id'] !== $component['product_id']) {
                    continue;
                }
                $units = min($need, $line['quantity'] - $taken[$index] - ($take[$index] ?? 0.0));
                if ($units > 0) {
                    $take[$index] = ($take[$index] ?? 0.0) + $units;
                    $value += $units * $line['price'];
                    $need -= $units;
                }
            }
        }
        $discount = round($value - $count * (float) $promo->bundle_price, 2);
        $replaced = 0.0;
        foreach ($take as $index => $units) {
            $replaced += $result[$index]['amount'] * $units / max(0.0001, $lines[$index]['quantity']);
        }
        if ($discount <= 0 || $discount <= round($replaced, 2) + 0.004) {
            return;
        }
        $cursor = 0.0;
        $lastIndex = array_key_last($take);
        foreach ($take as $index => $units) {
            $share = $index === $lastIndex ? round($discount - $cursor, 2) : round($discount * ($units * $lines[$index]['price']) / max(0.01, $value), 2);
            $cursor += $share;
            $lineTotal = round($lines[$index]['quantity'] * $lines[$index]['price'], 2);
            $kept = $result[$index]['amount'] - $result[$index]['amount'] * $units / max(0.0001, $lines[$index]['quantity']);
            $result[$index] = ['amount' => min($lineTotal, round($kept + $share, 2)), 'promo_id' => $promo->id, 'name' => $promo->name];
            $taken[$index] += $units;
        }
    }

    /**
     * @param  list<array{product_id: string, quantity: float|int|string}>  $items
     */
    public static function bundleBelowCost(string $tenantId, array $items, float $bundlePrice): bool
    {
        $cost = 0.0;
        foreach ($items as $item) {
            $unitCost = (float) (DB::table('product_variants')->where('tenant_id', $tenantId)->where('product_id', $item['product_id'])->orderBy('created_at')->value('cost_price') ?? 0);
            $cost += $unitCost * (float) $item['quantity'];
        }

        return $cost > 0 && $bundlePrice < $cost;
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
                $promo->bundle_list = collect(json_decode((string) ($promo->bundle_items ?? ''), true) ?: [])->values()->all();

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
