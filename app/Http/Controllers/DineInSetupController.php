<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Pengaturan dine-in: area dan meja, stasiun dapur (per kategori), serta modifier dan penempelannya ke menu.
 */
class DineInSetupController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $areas = DB::table('dining_areas')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get();
        $tables = DB::table('dining_tables')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('is_active', true)->orderBy('name')->get()->groupBy('dining_area_id');
        $stations = DB::table('kitchen_stations')->where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('name')->get();
        $categories = DB::table('product_categories')->where('tenant_id', $tenant->id)->orderBy('name')->get(['id', 'name', 'kitchen_station_id']);
        $groups = DB::table('modifier_groups')->where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('name')->get();
        $modifiers = DB::table('modifiers')->where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('name')->get()->groupBy('modifier_group_id');
        $products = DB::table('products')->where('tenant_id', $tenant->id)->where('is_active', true)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']);
        $attached = DB::table('product_modifier_groups')->where('tenant_id', $tenant->id)->get()->groupBy('product_id')->map(fn ($rows) => $rows->pluck('modifier_group_id')->all());
        $ingredients = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->where('products.tenant_id', $tenant->id)->where('products.is_active', true)
            ->where('products.track_stock', true)->whereNull('products.deleted_at')->orderBy('products.name')->get(['product_variants.id', 'products.name']);

        return view('dinein.setup', compact('areas', 'tables', 'stations', 'categories', 'groups', 'modifiers', 'products', 'attached', 'ingredients'));
    }

    public function storeArea(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['name' => ['required', 'string', 'max:80']]);
        DB::table('dining_areas')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'name' => $data['name'],
            'sort_order' => (int) DB::table('dining_areas')->where('outlet_id', $outlet->id)->max('sort_order') + 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('success', 'Area ditambahkan.');
    }

    public function storeTables(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['dining_area_id' => ['required', 'uuid'], 'names' => ['required', 'string', 'max:400'], 'seats' => ['nullable', 'integer', 'min:1', 'max:100']]);
        abort_unless(DB::table('dining_areas')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('id', $data['dining_area_id'])->exists(), 404);
        $names = collect(preg_split('/[,\n]+/', $data['names']))->map(fn ($name) => trim($name))->filter()->unique()->take(60);
        $added = 0;
        foreach ($names as $name) {
            $exists = DB::table('dining_tables')->where('outlet_id', $outlet->id)->where('name', $name)->first();
            if ($exists && $exists->is_active) {
                continue;
            }
            if ($exists) {
                DB::table('dining_tables')->where('id', $exists->id)->update(['is_active' => true, 'dining_area_id' => $data['dining_area_id'], 'seats' => $data['seats'] ?? 4, 'updated_at' => now()]);
            } else {
                DB::table('dining_tables')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'dining_area_id' => $data['dining_area_id'], 'name' => $name,
                    'seats' => $data['seats'] ?? 4, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
            $added++;
        }

        return back()->with('success', $added.' meja ditambahkan.');
    }

    public function storeStation(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['name' => ['required', 'string', 'max:60']]);
        DB::table('kitchen_stations')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $data['name'], 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('success', 'Stasiun dapur ditambahkan.');
    }

    public function categoryStation(Request $request, string $categoryId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['kitchen_station_id' => ['nullable', 'uuid']]);
        abort_unless(DB::table('product_categories')->where('tenant_id', $tenant->id)->where('id', $categoryId)->exists(), 404);
        if (! empty($data['kitchen_station_id'])) {
            abort_unless(DB::table('kitchen_stations')->where('tenant_id', $tenant->id)->where('id', $data['kitchen_station_id'])->where('is_active', true)->exists(), 404);
        }
        DB::table('product_categories')->where('id', $categoryId)->update(['kitchen_station_id' => ($data['kitchen_station_id'] ?? null) ?: null, 'updated_at' => now()]);

        return back()->with('success', 'Stasiun kategori disimpan. Berlaku untuk item yang dipesan setelah ini.');
    }

    public function storeGroup(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'min_select' => ['nullable', 'integer', 'min:0', 'max:20'], 'max_select' => ['nullable', 'integer', 'min:0', 'max:20']]);
        $min = (int) ($data['min_select'] ?? 0);
        $max = (int) ($data['max_select'] ?? 1);
        if ($max > 0 && $min > $max) {
            throw ValidationException::withMessages(['min_select' => 'Minimal tidak boleh lebih besar dari maksimal.']);
        }
        DB::table('modifier_groups')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $data['name'], 'min_select' => $min, 'max_select' => $max, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('success', 'Grup modifier ditambahkan.');
    }

    public function storeModifier(Request $request, string $groupId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'price_delta' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'ingredient_variant_id' => ['nullable', 'uuid'], 'ingredient_quantity' => ['nullable', 'numeric', 'gt:0', 'max:999999']]);
        abort_unless(DB::table('modifier_groups')->where('tenant_id', $tenant->id)->where('id', $groupId)->exists(), 404);
        if (! empty($data['ingredient_variant_id'])) {
            abort_unless(DB::table('product_variants')->where('tenant_id', $tenant->id)->where('id', $data['ingredient_variant_id'])->exists(), 404);
            if (empty($data['ingredient_quantity'])) {
                throw ValidationException::withMessages(['ingredient_quantity' => 'Isi jumlah bahan tambahan per porsi.']);
            }
        }
        DB::table('modifiers')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'modifier_group_id' => $groupId, 'name' => $data['name'], 'price_delta' => $data['price_delta'] ?? 0,
            'ingredient_variant_id' => ($data['ingredient_variant_id'] ?? null) ?: null, 'ingredient_quantity' => ! empty($data['ingredient_variant_id']) ? $data['ingredient_quantity'] : 0,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('success', 'Modifier ditambahkan.');
    }

    public function attachGroups(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['product_id' => ['required', 'uuid'], 'group_ids' => ['nullable', 'array'], 'group_ids.*' => ['uuid']]);
        abort_unless(DB::table('products')->where('tenant_id', $tenant->id)->where('id', $data['product_id'])->exists(), 404);
        $groupIds = DB::table('modifier_groups')->where('tenant_id', $tenant->id)->whereIn('id', $data['group_ids'] ?? [])->pluck('id');
        DB::transaction(function () use ($tenant, $data, $groupIds) {
            DB::table('product_modifier_groups')->where('tenant_id', $tenant->id)->where('product_id', $data['product_id'])->delete();
            foreach ($groupIds as $groupId) {
                DB::table('product_modifier_groups')->insert(['tenant_id' => $tenant->id, 'product_id' => $data['product_id'], 'modifier_group_id' => $groupId]);
            }
        });

        return back()->with('success', 'Modifier menu disimpan.');
    }

    /**
     * Menonaktifkan (bukan menghapus) agar riwayat pesanan tetap utuh.
     */
    public function deactivate(Request $request, string $type, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $table = ['areas' => 'dining_areas', 'tables' => 'dining_tables', 'stations' => 'kitchen_stations', 'groups' => 'modifier_groups', 'modifiers' => 'modifiers'][$type] ?? null;
        abort_unless($table !== null, 404);
        abort_unless(DB::table($table)->where('tenant_id', $tenant->id)->where('id', $id)->exists(), 404);
        if ($type === 'tables' && DB::table('dine_orders')->where('dining_table_id', $id)->where('status', 'open')->exists()) {
            throw ValidationException::withMessages(['table' => 'Meja sedang dipakai pesanan terbuka.']);
        }
        if ($type === 'areas') {
            if (DB::table('dining_tables')->where('dining_area_id', $id)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['area' => 'Nonaktifkan meja di area ini dulu.']);
            }
        }
        DB::table($table)->where('id', $id)->update(['is_active' => false, 'updated_at' => now()]);

        return back()->with('success', 'Dinonaktifkan.');
    }
}
