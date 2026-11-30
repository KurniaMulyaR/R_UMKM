<?php

namespace App\Http\Controllers;

use App\Support\PublicCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CatalogSettingsController extends Controller
{
    public function edit(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $products = DB::table('products')->leftJoin('product_categories', 'product_categories.id', '=', 'products.category_id')
            ->where('products.tenant_id', $tenant->id)->where('products.is_active', true)->whereNull('products.deleted_at')->orderBy('products.name')
            ->get(['products.id', 'products.name', 'products.show_in_catalog', 'product_categories.name as category_name']);

        return view('catalog.settings', ['tenant' => $tenant, 'settings' => PublicCatalog::settings($tenant), 'products' => $products, 'publicUrl' => route('catalog.public', $tenant->slug)]);
    }

    public function update(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate([
            'slug' => ['required', 'string', 'min:3', 'max:40', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('tenants', 'slug')->ignore($tenant->id)],
            'catalog_enabled' => ['nullable', 'boolean'], 'catalog_tagline' => ['nullable', 'string', 'max:160'], 'catalog_about' => ['nullable', 'string', 'max:800'],
            'catalog_whatsapp' => ['nullable', 'string', 'max:24'], 'catalog_address' => ['nullable', 'string', 'max:300'], 'catalog_hours' => ['nullable', 'string', 'max:200'],
        ]);
        if (in_array($data['slug'], PublicCatalog::RESERVED_SLUGS, true)) {
            throw ValidationException::withMessages(['slug' => 'Alamat ini tidak bisa dipakai. Pilih yang lain.']);
        }
        $whatsapp = PublicCatalog::normalizeWhatsapp($data['catalog_whatsapp'] ?? null);
        if ($whatsapp !== '' && ! preg_match('/^\d{9,15}$/', $whatsapp)) {
            throw ValidationException::withMessages(['catalog_whatsapp' => 'Nomor WhatsApp tidak valid.']);
        }
        $enabled = $request->boolean('catalog_enabled');
        if ($enabled && $whatsapp === '') {
            throw ValidationException::withMessages(['catalog_whatsapp' => 'Isi nomor WhatsApp agar pengunjung bisa memesan.']);
        }
        $settings = json_decode((string) $tenant->settings, true) ?: [];
        $settings['catalog_enabled'] = $enabled;
        $settings['catalog_tagline'] = $data['catalog_tagline'] ?? '';
        $settings['catalog_about'] = $data['catalog_about'] ?? '';
        $settings['catalog_whatsapp'] = $whatsapp;
        $settings['catalog_address'] = $data['catalog_address'] ?? '';
        $settings['catalog_hours'] = $data['catalog_hours'] ?? '';
        DB::table('tenants')->where('id', $tenant->id)->update(['slug' => $data['slug'], 'settings' => json_encode($settings), 'updated_at' => now()]);
        $this->audit($request, $tenant->id, ['slug' => $tenant->slug], ['slug' => $data['slug'], 'catalog_enabled' => $enabled]);

        return back()->with('success', 'Pengaturan toko online disimpan.');
    }

    public function products(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['visible' => ['nullable', 'array'], 'visible.*' => ['uuid']]);
        $visible = $data['visible'] ?? [];
        DB::transaction(function () use ($tenant, $visible): void {
            DB::table('products')->where('tenant_id', $tenant->id)->update(['show_in_catalog' => false, 'updated_at' => now()]);
            if ($visible) {
                DB::table('products')->where('tenant_id', $tenant->id)->whereIn('id', $visible)->update(['show_in_catalog' => true, 'updated_at' => now()]);
            }
        });
        $this->audit($request, $tenant->id, [], ['visible_products' => count($visible)], 'catalog.products_updated');

        return back()->with('success', count($visible).' produk ditampilkan di toko online.');
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(Request $request, string $tenantId, array $before, array $after, string $action = 'catalog.updated'): void
    {
        DB::table('audit_logs')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'outlet_id' => $request->attributes->get('outlet')->id ?? null, 'actor_user_id' => auth()->id(),
            'action' => $action, 'subject_type' => 'tenant', 'subject_id' => $tenantId, 'before' => json_encode($before), 'after' => json_encode($after),
            'ip_address' => $request->ip(), 'occurred_at' => now(),
        ]);
    }
}
