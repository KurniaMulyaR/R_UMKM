<?php

namespace Tests\Feature;

use App\Support\SiteBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductPhotoPreviewTest extends TestCase
{
    use RefreshDatabase;

    private string $teh = '';

    private function prepare(): void
    {
        Storage::fake('local');
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Foto', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $unit = DB::table('units')->value('id');
        $this->post(route('products.store'), ['name' => 'Teh Botol', 'unit_id' => $unit, 'price' => 5000, 'cost_price' => 3111, 'initial_stock' => 10])->assertRedirect(route('products.index'));
        $this->teh = (string) DB::table('products')->where('name', 'Teh Botol')->value('id');
        $this->put(route('catalog.settings.update'), ['slug' => 'warung-foto', 'catalog_enabled' => 1, 'catalog_whatsapp' => '081234567890'])->assertSessionHasNoErrors();
        $this->post(route('catalog.settings.products'), ['visible' => [$this->teh]])->assertSessionHasNoErrors();
    }

    /** @param  array<string, mixed>  $extra */
    private function saveSite(array $extra = []): \Illuminate\Testing\TestResponse
    {
        $draft = SiteBuilder::load(DB::table('tenants')->first())['draft'];

        return $this->put(route('site.update'), array_merge(['template' => $draft['template'], 'brand_color' => $draft['brand_color'], 'font' => $draft['font'], 'button_style' => $draft['button_style'],
            'blocks' => collect($draft['blocks'])->map(fn ($b) => ['type' => $b['type'], 'visible' => (int) $b['visible']])->all()], $extra));
    }

    public function test_product_photo_upload_replace_and_remove(): void
    {
        $this->prepare();
        $this->post('/products/'.$this->teh.'/foto', ['photo' => UploadedFile::fake()->image('teh.jpg', 800, 800)])->assertSessionHasNoErrors();
        $first = (string) DB::table('products')->where('id', $this->teh)->value('image_path');
        $this->assertStringStartsWith('site/'.DB::table('tenants')->value('id').'/produk-', $first);
        Storage::disk('local')->assertExists($first);
        $this->get('/products/'.$this->teh.'/foto')->assertOk();
        $this->get(route('products.edit', $this->teh))->assertOk()->assertSee('Ganti foto');

        $this->post('/products/'.$this->teh.'/foto', ['photo' => UploadedFile::fake()->image('teh2.png')])->assertSessionHasNoErrors();
        $second = (string) DB::table('products')->where('id', $this->teh)->value('image_path');
        $this->assertNotSame($first, $second);
        Storage::disk('local')->assertMissing($first);

        $this->delete('/products/'.$this->teh.'/foto')->assertSessionHasNoErrors();
        $this->assertNull(DB::table('products')->where('id', $this->teh)->value('image_path'));
        Storage::disk('local')->assertMissing($second);
        $this->get('/products/'.$this->teh.'/foto')->assertNotFound();
    }

    public function test_invalid_photo_is_rejected(): void
    {
        $this->prepare();
        $this->post('/products/'.$this->teh.'/foto', ['photo' => UploadedFile::fake()->create('x.txt', 5, 'text/plain')])->assertSessionHasErrors('photo');
        $this->post('/products/'.$this->teh.'/foto', ['photo' => UploadedFile::fake()->image('big.jpg')->size(5000)])->assertSessionHasErrors('photo');
        $this->post('/products/'.Str::uuid().'/foto', ['photo' => UploadedFile::fake()->image('a.jpg')])->assertNotFound();
        $this->assertNull(DB::table('products')->where('id', $this->teh)->value('image_path'));
    }

    public function test_public_photo_only_for_visible_products_and_shows_on_catalog(): void
    {
        $this->prepare();
        $this->post('/products/'.$this->teh.'/foto', ['photo' => UploadedFile::fake()->image('teh.jpg')])->assertSessionHasNoErrors();
        $this->post('/logout');

        $this->get(route('photo', ['warung-foto', $this->teh]))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get(route('catalog.public', 'warung-foto'))->assertOk()->assertSee('/toko/warung-foto/foto/'.$this->teh, false);
        $this->get(route('catalog.product', ['warung-foto', $this->teh]))->assertOk()->assertSee('og:image', false)->assertSee('/foto/'.$this->teh, false);
        $this->get(route('photo', ['warung-foto', (string) Str::uuid()]))->assertNotFound();
        $this->get(route('photo', ['warung-foto', 'bukan-uuid']))->assertNotFound();

        DB::table('products')->where('id', $this->teh)->update(['show_in_catalog' => false]);
        $this->get(route('photo', ['warung-foto', $this->teh]))->assertNotFound();
    }

    public function test_preview_shows_unpublished_draft_images_but_public_does_not(): void
    {
        $this->prepare();
        $this->saveSite(['cover' => UploadedFile::fake()->image('cover.jpg', 1200, 600), 'gallery_files' => [UploadedFile::fake()->image('g1.jpg')]])->assertSessionHasNoErrors();

        $this->get(route('site.preview.asset', 'cover'))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get(route('site.preview.asset', 'galeri-1'))->assertOk();
        $this->get(route('site.preview.asset', 'galeri-2'))->assertNotFound();
        $this->get(route('site.preview.asset', 'logo'))->assertNotFound();
        $this->get(route('site.preview'))->assertOk()->assertSee('pratinjau-aset/cover', false)->assertDontSee('/aset/cover', false);
        $this->get(route('catalog.asset', ['warung-foto', 'cover']))->assertNotFound();

        $this->post(route('site.publish'))->assertSessionHasNoErrors();
        $this->get(route('catalog.asset', ['warung-foto', 'cover']))->assertOk();
        $this->get(route('catalog.public', 'warung-foto'))->assertOk()->assertSee('/aset/cover', false)->assertDontSee('pratinjau-aset', false);
    }

    public function test_preview_asset_requires_login(): void
    {
        $this->prepare();
        $this->post('/logout');
        $this->get('/site/pratinjau-aset/cover')->assertRedirect();
    }
}
