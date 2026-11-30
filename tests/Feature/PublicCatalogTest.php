<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PublicCatalogTest extends TestCase
{
    use RefreshDatabase;

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Uji', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $unit = DB::table('units')->value('id');
        $this->post(route('products.store'), ['name' => 'Teh Botol', 'unit_id' => $unit, 'price' => 5000, 'cost_price' => 3111, 'initial_stock' => 10])->assertRedirect(route('products.index'));
        $this->post(route('products.store'), ['name' => 'Produk Rahasia', 'unit_id' => $unit, 'price' => 9000, 'cost_price' => 1, 'initial_stock' => 5])->assertRedirect(route('products.index'));
    }

    private function enableCatalog(array $visible): void
    {
        $this->put(route('catalog.settings.update'), [
            'slug' => 'warung-uji', 'catalog_enabled' => 1, 'catalog_whatsapp' => '0812-3456-7890', 'catalog_tagline' => 'Murah dan lengkap',
        ])->assertSessionHasNoErrors();
        $this->post(route('catalog.settings.products'), ['visible' => $visible])->assertSessionHasNoErrors();
    }

    public function test_catalog_is_not_public_until_enabled(): void
    {
        $this->prepare();
        $slug = DB::table('tenants')->value('slug');
        $this->post('/logout');

        $this->get(route('catalog.public', $slug))->assertNotFound();
    }

    public function test_public_page_shows_only_selected_products_without_cost_or_stock(): void
    {
        $this->prepare();
        $tehId = (string) DB::table('products')->where('name', 'Teh Botol')->value('id');
        $this->enableCatalog([$tehId]);
        $this->post('/logout');

        $this->get(route('catalog.public', 'warung-uji'))->assertOk()
            ->assertSee('Teh Botol')->assertSee('Rp 5.000')->assertSee('Tersedia')->assertSee('Murah dan lengkap')
            ->assertDontSee('Produk Rahasia')->assertDontSee('3.111')->assertDontSee('3111');
        $this->get(route('catalog.product', ['warung-uji', $tehId]))->assertOk()->assertSee('wa.me/6281234567890');
        $secretId = (string) DB::table('products')->where('name', 'Produk Rahasia')->value('id');
        $this->get(route('catalog.product', ['warung-uji', $secretId]))->assertNotFound();
        $this->get(route('catalog.public', ['slug' => 'warung-uji', 'q' => 'zzz']))->assertOk()->assertSee('Belum ada produk');
    }

    public function test_out_of_stock_product_is_marked_habis(): void
    {
        $this->prepare();
        $tehId = (string) DB::table('products')->where('name', 'Teh Botol')->value('id');
        $this->enableCatalog([$tehId]);
        DB::table('stock_balances')->update(['quantity_on_hand' => 0]);
        $this->post('/logout');

        $this->get(route('catalog.public', 'warung-uji'))->assertOk()->assertSee('Habis');
    }

    public function test_suspended_business_catalog_is_hidden(): void
    {
        $this->prepare();
        $this->enableCatalog([(string) DB::table('products')->value('id')]);
        DB::table('tenants')->update(['status' => 'suspended']);
        $this->post('/logout');

        $this->get(route('catalog.public', 'warung-uji'))->assertNotFound();
    }

    public function test_settings_validate_whatsapp_and_slug(): void
    {
        $this->prepare();
        $this->put(route('catalog.settings.update'), ['slug' => 'warung-uji', 'catalog_enabled' => 1, 'catalog_whatsapp' => ''])->assertSessionHasErrors('catalog_whatsapp');
        $this->put(route('catalog.settings.update'), ['slug' => 'login', 'catalog_whatsapp' => '08123456789'])->assertSessionHasErrors('slug');
        $this->put(route('catalog.settings.update'), ['slug' => 'Warung Uji!', 'catalog_whatsapp' => '08123456789'])->assertSessionHasErrors('slug');
    }
}
