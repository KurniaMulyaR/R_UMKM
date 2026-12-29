<?php

namespace Tests\Feature;

use App\Support\SiteBuilder;
use App\Support\SiteCss;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SitePagesCssTest extends TestCase
{
    use RefreshDatabase;

    private function prepare(string $plan = 'free'): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Blog', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->put(route('catalog.settings.update'), ['slug' => 'warung-blog', 'catalog_enabled' => 1, 'catalog_whatsapp' => '081234567890'])->assertSessionHasNoErrors();
        DB::table('tenants')->update(['plan' => $plan]);
    }

    /** @param  array<string, mixed>  $extra */
    private function saveSite(array $extra = []): \Illuminate\Testing\TestResponse
    {
        $draft = SiteBuilder::load(DB::table('tenants')->first())['draft'];

        return $this->put(route('site.update'), array_merge(['template' => $draft['template'], 'brand_color' => $draft['brand_color'], 'font' => $draft['font'], 'button_style' => $draft['button_style'],
            'blocks' => collect($draft['blocks'])->map(fn ($b) => ['type' => $b['type'], 'visible' => (int) $b['visible']])->all()], $extra));
    }

    public function test_published_page_and_blog_are_public_and_drafts_are_hidden(): void
    {
        $this->prepare();
        $this->post(route('site.pages.store'), ['type' => 'page', 'title' => 'Tentang Kami', 'body' => "## Cerita\n\nKami buka sejak 2010.\nSetiap hari.\n\n<script>alert(1)</script>", 'is_published' => 1])->assertSessionHasNoErrors();
        $this->post(route('site.pages.store'), ['type' => 'post', 'title' => 'Tips Memilih Beras', 'excerpt' => 'Panduan singkat', 'body' => 'Pilih beras yang bersih.', 'is_published' => 1])->assertSessionHasNoErrors();
        $this->post(route('site.pages.store'), ['type' => 'page', 'title' => 'Rahasia Draf', 'body' => 'belum terbit'])->assertSessionHasNoErrors();
        $this->post('/logout');

        $this->get(route('catalog.page', ['warung-blog', 'tentang-kami']))->assertOk()->assertSee('<h2>Cerita</h2>', false)->assertSee('Kami buka sejak 2010.<br />', false)
            ->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
        $this->get(route('catalog.page', ['warung-blog', 'rahasia-draf']))->assertNotFound();
        $this->get(route('catalog.blog', 'warung-blog'))->assertOk()->assertSee('Tips Memilih Beras')->assertSee('Panduan singkat')->assertDontSee('Rahasia Draf');
        $this->get(route('catalog.public', 'warung-blog'))->assertOk()->assertSee('/halaman/tentang-kami', false)->assertSee('/blog', false);
        $this->get(route('catalog.sitemap', 'warung-blog'))->assertOk()->assertSee('/halaman/tentang-kami', false)->assertSee('/blog', false)->assertDontSee('rahasia-draf');
    }

    public function test_slug_is_unique_per_tenant_and_pages_can_be_edited_and_deleted(): void
    {
        $this->prepare();
        $this->post(route('site.pages.store'), ['type' => 'page', 'title' => 'Cara Pesan', 'body' => 'Satu', 'is_published' => 1])->assertSessionHasNoErrors();
        $this->post(route('site.pages.store'), ['type' => 'page', 'title' => 'Cara Pesan', 'body' => 'Dua'])->assertSessionHasErrors('slug');
        $id = (string) DB::table('site_pages')->value('id');

        $this->put(route('site.pages.update', $id), ['type' => 'page', 'title' => 'Cara Pesan Baru', 'slug' => 'cara-pesan', 'body' => 'Tiga'])->assertSessionHasNoErrors();
        $row = DB::table('site_pages')->first();
        $this->assertSame('Cara Pesan Baru', $row->title);
        $this->assertSame(0, (int) $row->is_published);
        $this->assertNull($row->published_at);
        $this->get(route('site.pages', ['edit' => $id]))->assertOk()->assertSee('Cara Pesan Baru');
        $this->delete(route('site.pages.destroy', $id))->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('site_pages')->count());
        $this->delete(route('site.pages.destroy', $id))->assertNotFound();
    }

    public function test_blog_is_not_found_without_posts(): void
    {
        $this->prepare();
        $this->get(route('catalog.blog', 'warung-blog'))->assertNotFound();
    }

    public function test_custom_css_is_pro_only_sanitized_and_rendered_after_publish(): void
    {
        $this->prepare('free');
        $this->saveSite(['custom_css' => '.block h2{color:#c00}'])->assertSessionHasErrors('custom_css');

        DB::table('tenants')->update(['plan' => 'pro']);
        $this->saveSite(['custom_css' => '.block h2{color:#c00}'])->assertSessionHasNoErrors();
        $this->get(route('catalog.public', 'warung-blog'))->assertDontSee('color:#c00', false);
        $this->post(route('site.publish'))->assertSessionHasNoErrors();
        $this->get(route('catalog.public', 'warung-blog'))->assertSee('<style>.block h2{color:#c00}</style>', false);

        DB::table('tenants')->update(['plan' => 'free']);
        $this->get(route('catalog.public', 'warung-blog'))->assertDontSee('color:#c00', false);
    }

    public function test_dangerous_css_is_rejected(): void
    {
        $this->prepare('pro');
        foreach (['a{background:url(http://x/y.png)}', '@import "http://x/a.css";', 'a{position:fixed;top:0}', '.madeby{display:none}', '#order-box{display:none}', 'a{color:red}</style><script>x</script>', 'a{width:expression(1)}', 'a{color:red'] as $css) {
            $this->saveSite(['custom_css' => $css])->assertSessionHasErrors('custom_css');
        }
        $this->assertSame('', SiteBuilder::load(DB::table('tenants')->first())['draft']['custom_css']);
    }

    public function test_sanitizer_keeps_safe_css(): void
    {
        $this->assertSame('@media (max-width:600px){.block h2{color:#111}}', SiteCss::sanitize("/* judul */\n@media (max-width:600px){.block h2{color:#111}}"));
        $this->assertSame('body{text-transform:uppercase}', SiteCss::sanitize('body{text-transform:uppercase}'));
        $this->assertSame('', SiteCss::sanitize('   '));
    }
}
