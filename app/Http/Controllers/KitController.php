<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Produk kit/paket: satu produk jual yang terdiri dari beberapa produk stok.
 * Kit tidak punya stok sendiri. Menjual kit memotong stok komponennya lewat mesin resep yang sama
 * (movement `recipe_usage`), jadi void, jurnal HPP, dan pemeriksaan stok ikut berlaku.
 */
class KitController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $kits = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->where('products.tenant_id', $tenant->id)->where('products.product_type', 'kit')
            ->where('products.is_active', true)->whereNull('products.deleted_at')->where('product_variants.is_active', true)->orderBy('products.name')
            ->get(['product_variants.id', 'products.name', 'products.sku'])
            ->map(function ($kit) use ($tenant, $outlet) {
                $components = $this->components($tenant->id, $outlet->id, $kit->id);
                $kit->components = $components;
                $kit->available = self::availableQuantity($components);
                $kit->cost = round((float) $components->sum(fn ($line) => $line->quantity * $line->unit_cost), 2);
                $kit->price = $this->price($tenant->id, $outlet->id, $kit->id);

                return $kit;
            });

        return view('kits.index', compact('kits'));
    }

    public function create(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');

        return view('kits.form', ['kit' => null, 'lines' => collect(), 'components' => $this->usableComponents($tenant->id), 'categories' => $this->categories($tenant->id), 'units' => DB::table('units')->where('tenant_id', $tenant->id)->orderBy('name')->get(), 'price' => 0, 'cost' => 0, 'available' => null]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'], 'sku' => ['nullable', 'string', 'max:80'], 'category_id' => ['nullable', 'uuid'], 'unit_id' => ['required', 'uuid'], 'price' => ['required', 'numeric', 'min:0', 'max:99999999999'],
            'lines' => ['required', 'array', 'min:1', 'max:40'], 'lines.*.component_variant_id' => ['required', 'uuid', 'distinct'], 'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'],
        ]);
        abort_unless(DB::table('units')->where('tenant_id', $tenant->id)->where('id', $data['unit_id'])->exists(), 422);
        if (! empty($data['category_id'])) {
            abort_unless(DB::table('product_categories')->where('tenant_id', $tenant->id)->where('id', $data['category_id'])->whereNull('deleted_at')->exists(), 404);
        }
        $this->assertComponents($tenant->id, $data['lines']);
        $sku = trim($data['sku'] ?? '') ?: 'KIT-'.Str::upper(Str::random(8));
        if (DB::table('products')->where('tenant_id', $tenant->id)->where('sku', $sku)->exists()) {
            throw ValidationException::withMessages(['sku' => 'SKU sudah dipakai usaha ini.']);
        }

        $productId = (string) Str::uuid();
        $variantId = (string) Str::uuid();
        DB::transaction(function () use ($tenant, $outlet, $data, $sku, $productId, $variantId) {
            $now = now($tenant->timezone);
            DB::table('products')->insert(['id' => $productId, 'tenant_id' => $tenant->id, 'category_id' => $data['category_id'] ?? null, 'base_unit_id' => $data['unit_id'], 'sku' => $sku, 'name' => $data['name'],
                'product_type' => 'kit', 'track_stock' => false, 'show_in_product_stock' => false, 'allow_negative_stock' => false, 'is_weighed' => false, 'is_serialized' => false, 'min_stock' => 0,
                'is_favorite' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('product_variants')->insert(['id' => $variantId, 'tenant_id' => $tenant->id, 'product_id' => $productId, 'name' => 'Default', 'sku' => $sku, 'cost_price' => 0, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('product_prices')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'product_variant_id' => $variantId, 'outlet_id' => $outlet->id, 'unit_id' => $data['unit_id'], 'price_type' => 'retail',
                'price' => $data['price'], 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('stock_balances')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'product_variant_id' => $variantId, 'quantity_on_hand' => 0, 'inventory_value' => 0,
                'average_cost' => 0, 'version' => 0, 'created_at' => $now, 'updated_at' => $now]);
            $this->saveComponents($tenant->id, $variantId, $data['lines'], $now);
        });

        return redirect()->route('kits.edit', $variantId)->with('success', 'Paket dibuat. Menjualnya akan memotong stok komponen.');
    }

    public function edit(Request $request, string $variantId): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $kit = $this->kitVariant($tenant->id, $variantId);
        $lines = $this->components($tenant->id, $outlet->id, $variantId);

        return view('kits.form', ['kit' => $kit, 'lines' => $lines, 'components' => $this->usableComponents($tenant->id), 'categories' => $this->categories($tenant->id), 'units' => collect(),
            'price' => $this->price($tenant->id, $outlet->id, $variantId), 'cost' => round((float) $lines->sum(fn ($line) => $line->quantity * $line->unit_cost), 2), 'available' => self::availableQuantity($lines)]);
    }

    public function update(Request $request, string $variantId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $kit = $this->kitVariant($tenant->id, $variantId);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'], 'price' => ['required', 'numeric', 'min:0', 'max:99999999999'],
            'lines' => ['required', 'array', 'min:1', 'max:40'], 'lines.*.component_variant_id' => ['required', 'uuid', 'distinct'], 'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'],
        ]);
        $this->assertComponents($tenant->id, $data['lines']);

        DB::transaction(function () use ($tenant, $outlet, $kit, $variantId, $data) {
            $now = now($tenant->timezone);
            DB::table('products')->where('id', $kit->product_id)->update(['name' => $data['name'], 'updated_at' => $now]);
            $current = $this->price($tenant->id, $outlet->id, $variantId);
            if (abs($current - (float) $data['price']) > 0.004) {
                DB::table('product_prices')->where('tenant_id', $tenant->id)->where('product_variant_id', $variantId)->where('outlet_id', $outlet->id)->where('price_type', 'retail')->where('is_active', true)
                    ->update(['is_active' => false, 'valid_until' => $now, 'updated_at' => $now]);
                DB::table('product_prices')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'product_variant_id' => $variantId, 'outlet_id' => $outlet->id, 'unit_id' => $kit->unit_id,
                    'price_type' => 'retail', 'price' => $data['price'], 'valid_from' => $now, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
            $recipe = DB::table('recipes')->where('tenant_id', $tenant->id)->where('product_variant_id', $variantId)->first();
            if ($recipe) {
                DB::table('recipe_ingredients')->where('recipe_id', $recipe->id)->delete();
                DB::table('recipes')->where('id', $recipe->id)->delete();
            }
            $this->saveComponents($tenant->id, $variantId, $data['lines'], $now);
        });

        return redirect()->route('kits.edit', $variantId)->with('success', 'Paket disimpan.');
    }

    public function destroy(Request $request, string $variantId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $kit = $this->kitVariant($tenant->id, $variantId);
        DB::table('products')->where('id', $kit->product_id)->update(['is_active' => false, 'updated_at' => now()]);

        return redirect()->route('kits.index')->with('success', 'Paket dinonaktifkan. Riwayat penjualan tetap tersimpan.');
    }

    /**
     * Jumlah kit yang bisa dirakit dari stok komponen; komponen yang paling terbatas menentukan.
     *
     * @param  \Illuminate\Support\Collection<int, \stdClass>  $components
     */
    public static function availableQuantity($components): int
    {
        if ($components->isEmpty()) {
            return 0;
        }

        return (int) max(0, floor($components->map(fn ($line) => $line->quantity > 0 ? $line->on_hand / $line->quantity : 0)->min() + 0.00001));
    }

    /**
     * @return \Illuminate\Support\Collection<int, \stdClass>
     */
    private function components(string $tenantId, string $outletId, string $kitVariantId)
    {
        $recipe = DB::table('recipes')->where('tenant_id', $tenantId)->where('product_variant_id', $kitVariantId)->first();
        if (! $recipe) {
            return collect();
        }

        return DB::table('recipe_ingredients')->join('product_variants', 'product_variants.id', '=', 'recipe_ingredients.ingredient_variant_id')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->join('units', 'units.id', '=', 'products.base_unit_id')
            ->leftJoin('stock_balances', fn ($join) => $join->on('stock_balances.product_variant_id', '=', 'product_variants.id')->where('stock_balances.outlet_id', $outletId))
            ->where('recipe_ingredients.recipe_id', $recipe->id)->orderBy('products.name')
            ->get(['recipe_ingredients.ingredient_variant_id as variant_id', 'recipe_ingredients.quantity', 'products.name', 'units.symbol', 'stock_balances.quantity_on_hand', 'stock_balances.average_cost', 'product_variants.cost_price'])
            ->map(function ($row) {
                $row->quantity = (float) $row->quantity;
                $row->on_hand = (float) ($row->quantity_on_hand ?? 0);
                $row->unit_cost = (float) ($row->average_cost ?? 0) > 0 ? (float) $row->average_cost : (float) ($row->cost_price ?? 0);

                return $row;
            });
    }

    private function usableComponents(string $tenantId)
    {
        return DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->join('units', 'units.id', '=', 'products.base_unit_id')
            ->where('products.tenant_id', $tenantId)->where('products.track_stock', true)->where('products.is_active', true)->where('product_variants.is_active', true)->whereNull('products.deleted_at')
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('recipes')->whereColumn('recipes.product_variant_id', 'product_variants.id'))
            ->orderBy('products.name')->get(['product_variants.id', 'products.name', 'units.symbol']);
    }

    private function categories(string $tenantId)
    {
        return DB::table('product_categories')->where('tenant_id', $tenantId)->whereNull('deleted_at')->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get();
    }

    /**
     * @param  list<array{component_variant_id: string, quantity: numeric-string|float}>  $lines
     */
    private function assertComponents(string $tenantId, array $lines): void
    {
        $usable = $this->usableComponents($tenantId)->pluck('id')->all();
        foreach ($lines as $line) {
            if (! in_array($line['component_variant_id'], $usable, true)) {
                throw ValidationException::withMessages(['lines' => 'Komponen harus produk berstok yang aktif dan bukan menu atau paket lain.']);
            }
        }
    }

    /**
     * @param  list<array{component_variant_id: string, quantity: numeric-string|float}>  $lines
     */
    private function saveComponents(string $tenantId, string $variantId, array $lines, $now): void
    {
        $recipeId = (string) Str::uuid();
        DB::table('recipes')->insert(['id' => $recipeId, 'tenant_id' => $tenantId, 'product_variant_id' => $variantId, 'yield_quantity' => 1, 'created_at' => $now, 'updated_at' => $now]);
        foreach ($lines as $line) {
            DB::table('recipe_ingredients')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'recipe_id' => $recipeId, 'ingredient_variant_id' => $line['component_variant_id'],
                'quantity' => $line['quantity'], 'waste_percent' => 0, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    private function price(string $tenantId, string $outletId, string $variantId): float
    {
        return (float) (DB::table('product_prices')->join('product_variants', 'product_variants.id', '=', 'product_prices.product_variant_id')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('product_prices.tenant_id', $tenantId)->where('product_prices.product_variant_id', $variantId)->whereColumn('product_prices.unit_id', 'products.base_unit_id')->where('product_prices.price_type', 'retail')
            ->where('product_prices.is_active', true)->where(fn ($query) => $query->whereNull('product_prices.outlet_id')->orWhere('product_prices.outlet_id', $outletId))
            ->orderByRaw('product_prices.outlet_id = ? desc', [$outletId])->value('product_prices.price') ?? 0);
    }

    private function kitVariant(string $tenantId, string $variantId): object
    {
        $kit = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->where('products.tenant_id', $tenantId)->where('product_variants.id', $variantId)
            ->where('products.product_type', 'kit')->whereNull('products.deleted_at')->first(['product_variants.id', 'products.id as product_id', 'products.name', 'products.sku', 'products.base_unit_id as unit_id', 'products.is_active']);
        abort_unless($kit !== null, 404);

        return $kit;
    }
}
