<?php

namespace Tests\Feature;

use App\Support\SiteBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SiteBuilderTest extends TestCase
{
    use RefreshDatabase;

    private string $teh = '';

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Uji', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $unit = DB::table('units')->value('id');
        $this->post(route('products.store'), ['name' => 'Teh Botol', 'unit_id' => $unit, 'price' => 5000, 'cost_price' => 3111, 'initial_stock' => 10])->assertRedirect(route('products.index'));
        $this->teh = (string) DB::table('products')->where('name', 'Teh Botol')->value('id');
        $this->put(route('catalog.settings.update'), ['slug' => 'warung-uji', 'catalog_enabled' => 1, 'catalog_whatsapp' => '081234567890', 'catalog_tagline' => 'Murah dan lengkap untuk keluarga'])->assertSessionHasNoErrors();
        $this->post(route('catalog.settings.products'), ['visible' => [$this->teh]])->assertSessionHasNoErrors();
    }

    /** @return array<string, mixed> */
    private function form(array $override = []): array
    {
        $draft = SiteBuilder::load(DB::table('tenants')->first())['draft'];

        return array_merge([
            'template' => $draft['template'], 'brand_color' => $draft['brand_color'], 'font' => $draft['font'], 'button_style' => $draft['button_style'],
            'blocks' => array_map(fn ($b) => ['type' => $b['type'], 'visible' => $b['visible'] ? 1 : 0], $draft['blocks']),
        ], $override);
    }

    public function test_draft_is_hidden_until_published(): void
    {
        $this->prepare();
        $this->put(route('site.update'), $this->form(['promo_title' => 'Diskon Gajian', 'promo_text' => 'Potongan 10 persen']))->assertSessionHasNoErrors();
        $blocks = SiteBuilder::load(DB::table('tenants')->first())['draft']['blocks'];
        $this->put(route('site.update'), $this->form(['promo_title' => 'Diskon Gajian', 'promo_text' => 'Potongan 10 persen', 'blocks' => array_map(fn ($b) => ['type' => $b['type'], 'visible' => 1], $blocks)]))->assertSessionHasNoErrors();

        $this->get(route('catalog.public', 'warung-uji'))->assertOk()->assertDontSee('Diskon Gajian');
        $this->get(route('site.preview'))->assertOk()->assertSee('Diskon Gajian')->assertSee('noindex', false);

        $this->post(route('site.publish'))->assertSessionHasNoErrors();
        $this->get(route('catalog.public', 'warung-uji'))->assertOk()->assertSee('Diskon Gajian')->assertSee('Teh Botol');
    }

    public function test_changing_template_keeps_content_and_moving_block_changes_order(): void
    {
        $this->prepare();
        $this->put(route('site.update'), $this->form(['promo_title' => 'Promo Saya', 'social' => ['instagram' => '@warunguji']]))->assertSessionHasNoErrors();
        $this->put(route('site.update'), $this->form(['template' => 'fnb', 'promo_title' => 'Promo Saya', 'social' => ['instagram' => 'warunguji']]))->assertSessionHasNoErrors();
        $draft = SiteBuilder::load(DB::table('tenants')->first())['draft'];
        $this->assertSame('fnb', $draft['template']);
        $this->assertSame('Promo Saya', $draft['promo_title']);
        $this->assertSame('warunguji', $draft['social']['instagram']);
        $this->assertSame('catalog', $draft['blocks'][1]['type']);

        $this->put(route('site.update'), $this->form(['template' => 'fnb', 'move' => 'catalog:up']))->assertSessionHasNoErrors();
        $draft = SiteBuilder::load(DB::table('tenants')->first())['draft'];
        $this->assertSame('catalog', $draft['blocks'][0]['type']);
    }

    public function test_invalid_color_and_social_handle_are_rejected(): void
    {
        $this->prepare();
        $this->put(route('site.update'), $this->form(['brand_color' => 'red; background:url(x)']))->assertSessionHasErrors('brand_color');
        $this->put(route('site.update'), $this->form(['social' => ['instagram' => '"><script>']]))->assertSessionHasErrors('social.instagram');
    }

    public function test_page_has_canonical_json_ld_sitemap_and_robots(): void
    {
        $this->prepare();
        $this->post('/logout');
        $page = $this->get(route('catalog.public', 'warung-uji'))->assertOk();
        $page->assertSee('rel="canonical"', false)->assertSee('application/ld+json', false)->assertSee('"@type"', false);
        $this->get(route('catalog.sitemap', 'warung-uji'))->assertOk()->assertSee('/produk/'.$this->teh, false);
        $this->get(route('catalog.robots', 'warung-uji'))->assertOk()->assertSee('Sitemap:', false);
    }

    public function test_visits_and_whatsapp_clicks_are_counted_and_bots_ignored(): void
    {
        $this->prepare();
        $this->post('/logout');
        $this->get(route('catalog.public', ['slug' => 'warung-uji', 'utm_source' => 'fb_ads']))->assertOk();
        $this->get(route('catalog.public', 'warung-uji'), ['User-Agent' => 'Googlebot/2.1'])->assertOk();
        $this->post(route('catalog.click', 'warung-uji'), ['product' => $this->teh])->assertOk();
        $this->get(route('catalog.product', ['warung-uji', $this->teh]))->assertOk();

        $this->assertSame(1, (int) DB::table('site_stats_daily')->where('kind', 'visit')->sum('total'));
        $this->assertSame(1, (int) DB::table('site_stats_daily')->where('kind', 'wa_click')->sum('total'));
        $this->assertSame(1, (int) DB::table('site_stats_daily')->where('kind', 'product_view')->sum('total'));
        $this->assertSame('iklan', DB::table('site_stats_daily')->where('kind', 'visit')->value('source'));
    }

    public function test_badge_is_shown_on_free_plan_and_hidden_on_pro(): void
    {
        $this->prepare();
        $this->post('/logout');
        $this->get(route('catalog.public', 'warung-uji'))->assertSee('Dibuat dengan R Kasir');
        DB::table('tenants')->update(['plan' => 'pro']);
        $this->get(route('catalog.public', 'warung-uji'))->assertDontSee('Dibuat dengan R Kasir');
    }

    public function test_seo_score_improves_when_profile_is_filled(): void
    {
        $this->prepare();
        $tenant = DB::table('tenants')->first();
        $site = SiteBuilder::load($tenant)['draft'];
        $catalog = \App\Support\PublicCatalog::settings($tenant);
        $before = \App\Support\SiteSeo::score($tenant, $site, $catalog, false)['score'];
        $catalog['address'] = 'Jl. Mawar No. 1, Bekasi';
        $after = \App\Support\SiteSeo::score($tenant, $site, $catalog, true)['score'];
        $this->assertGreaterThan($before, $after);
        $this->get(route('site.edit'))->assertOk()->assertSee('Skor SEO');
    }
}
