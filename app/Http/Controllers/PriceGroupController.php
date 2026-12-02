<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PriceGroupController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $groups = DB::table('customer_groups')->where('tenant_id', $tenant->id)->orderBy('name')->get()->map(function ($group) {
            $group->members = DB::table('customers')->where('customer_group_id', $group->id)->count();
            $group->overrides = DB::table('group_prices')->where('customer_group_id', $group->id)->count();

            return $group;
        });

        return view('price-groups.index', compact('groups'));
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100']]);
        if (DB::table('customer_groups')->where('tenant_id', $tenant->id)->where('name', trim($data['name']))->exists()) {
            throw ValidationException::withMessages(['name' => 'Nama kelompok sudah dipakai.']);
        }
        $id = (string) Str::uuid();
        DB::table('customer_groups')->insert(['id' => $id, 'tenant_id' => $tenant->id, 'name' => trim($data['name']), 'discount_percent' => (float) ($data['discount_percent'] ?? 0), 'created_at' => now(), 'updated_at' => now()]);
        $this->audit($request, 'price_group.created', $id, ['name' => trim($data['name'])]);

        return redirect()->route('price-groups.show', $id)->with('success', 'Kelompok harga dibuat.');
    }

    public function show(Request $request, string $id): View
    {
        $tenant = $request->attributes->get('tenant');
        $group = $this->find($tenant->id, $id);
        $overrides = DB::table('group_prices')->join('product_variants', 'product_variants.id', '=', 'group_prices.product_variant_id')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('group_prices.customer_group_id', $id)->orderBy('products.name')->get(['group_prices.id', 'products.name', 'product_variants.name as variant_name', 'group_prices.price']);
        $variants = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->where('products.tenant_id', $tenant->id)->where('products.is_active', true)
            ->whereNull('products.deleted_at')->orderBy('products.name')->get(['product_variants.id', 'products.name', 'product_variants.name as variant_name']);
        $members = DB::table('customers')->where('tenant_id', $tenant->id)->where('customer_group_id', $id)->orderBy('name')->get(['id', 'name', 'phone']);
        $candidates = DB::table('customers')->where('tenant_id', $tenant->id)->where('is_active', true)->whereNull('deleted_at')
            ->where(fn ($query) => $query->whereNull('customer_group_id')->orWhere('customer_group_id', '!=', $id))->orderBy('name')->get(['id', 'name']);

        return view('price-groups.show', compact('group', 'overrides', 'variants', 'members', 'candidates'));
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $group = $this->find($tenant->id, $id);
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100']]);
        if (DB::table('customer_groups')->where('tenant_id', $tenant->id)->where('name', trim($data['name']))->where('id', '!=', $id)->exists()) {
            throw ValidationException::withMessages(['name' => 'Nama kelompok sudah dipakai.']);
        }
        DB::table('customer_groups')->where('id', $id)->update(['name' => trim($data['name']), 'discount_percent' => (float) ($data['discount_percent'] ?? 0), 'updated_at' => now()]);
        $this->audit($request, 'price_group.updated', $id, ['name' => $group->name, 'discount_percent' => (float) $group->discount_percent], ['name' => trim($data['name']), 'discount_percent' => (float) ($data['discount_percent'] ?? 0)]);

        return back()->with('success', 'Kelompok harga diperbarui.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $group = $this->find($tenant->id, $id);
        DB::transaction(function () use ($tenant, $id) {
            DB::table('customers')->where('tenant_id', $tenant->id)->where('customer_group_id', $id)->update(['customer_group_id' => null, 'updated_at' => now()]);
            DB::table('customer_groups')->where('id', $id)->delete();
        });
        $this->audit($request, 'price_group.deleted', $id, ['name' => $group->name]);

        return redirect()->route('price-groups.index')->with('success', 'Kelompok harga dihapus. Pelanggan di dalamnya kembali ke harga umum.');
    }

    public function storeOverride(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $this->find($tenant->id, $id);
        $data = $request->validate(['product_variant_id' => ['required', 'uuid'], 'price' => ['required', 'numeric', 'min:0', 'max:99999999999']]);
        abort_unless(DB::table('product_variants')->where('tenant_id', $tenant->id)->where('id', $data['product_variant_id'])->exists(), 404);
        DB::table('group_prices')->updateOrInsert(
            ['customer_group_id' => $id, 'product_variant_id' => $data['product_variant_id'], 'unit_id' => null],
            ['id' => DB::table('group_prices')->where('customer_group_id', $id)->where('product_variant_id', $data['product_variant_id'])->whereNull('unit_id')->value('id') ?? (string) Str::uuid(),
                'tenant_id' => $tenant->id, 'price' => (float) $data['price'], 'created_at' => now(), 'updated_at' => now()],
        );

        return back()->with('success', 'Harga khusus disimpan.');
    }

    public function destroyOverride(Request $request, string $id, string $priceId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $this->find($tenant->id, $id);
        DB::table('group_prices')->where('tenant_id', $tenant->id)->where('customer_group_id', $id)->where('id', $priceId)->delete();

        return back()->with('success', 'Harga khusus dihapus.');
    }

    public function assign(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $this->find($tenant->id, $id);
        $data = $request->validate(['customer_id' => ['required', 'uuid']]);
        $updated = DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $data['customer_id'])->update(['customer_group_id' => $id, 'updated_at' => now()]);
        abort_unless($updated, 404);
        $this->audit($request, 'price_group.member_added', $id, ['customer_id' => $data['customer_id']]);

        return back()->with('success', 'Pelanggan dimasukkan ke kelompok.');
    }

    public function unassign(Request $request, string $id, string $customerId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $this->find($tenant->id, $id);
        DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $customerId)->where('customer_group_id', $id)->update(['customer_group_id' => null, 'updated_at' => now()]);

        return back()->with('success', 'Pelanggan dikeluarkan dari kelompok.');
    }

    private function find(string $tenantId, string $id): object
    {
        $group = DB::table('customer_groups')->where('tenant_id', $tenantId)->where('id', $id)->first();
        abort_unless($group, 404);

        return $group;
    }

    /**
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>  $before
     */
    private function audit(Request $request, string $action, string $id, array $after, array $before = []): void
    {
        $tenant = $request->attributes->get('tenant');
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $request->attributes->get('outlet')->id ?? null, 'actor_user_id' => auth()->id(),
            'action' => $action, 'subject_type' => 'customer_group', 'subject_id' => $id, 'before' => $before ? json_encode($before) : null, 'after' => json_encode($after), 'ip_address' => $request->ip(), 'occurred_at' => now($tenant->timezone)]);
    }
}
