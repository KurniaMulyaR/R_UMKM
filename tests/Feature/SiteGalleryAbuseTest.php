<?php

namespace Tests\Feature;

use App\Support\SiteBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class SiteGalleryAbuseTest extends TestCase
{
    use RefreshDatabase;

    private function prepare(): void
    {
        Storage::fake('local');
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Galeri', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->put(route('catalog.settings.update'), ['slug' => 'warung-galeri', 'catalog_enabled' => 1, 'catalog_whatsapp' => '081234567890'])->assertSessionHasNoErrors();
    }

    /** @param  array<string, mixed>  $extra */
    private function saveSite(array $extra = []): \Illuminate\Testing\TestResponse
    {
        $draft = SiteBuilder::load(DB::table('tenants')->first())['draft'];
        $blocks = collect($draft['blocks'])->map(fn ($b) => ['type' => $b['type'], 'visible' => $b['type'] === 'gallery' ? 1 : (int) $b['visible']])->all();

        return $this->put(route('site.update'), array_merge(['template' => $draft['template'], 'brand_color' => $draft['brand_color'], 'font' => $draft['font'], 'button_style' => $draft['button_style'], 'blocks' => $blocks], $extra));
    }

    private function gallery(): array
    {
        return SiteBuilder::load(DB::table('tenants')->first())['draft']['gallery'];
    }

    public function test_gallery_photos_stay_in_draft_until_published(): void
    {
        $this->prepare();
        $this->saveSite(['gallery_files' => [UploadedFile::fake()->image('a.jpg', 800, 600), UploadedFile::fake()->image('b.png', 400, 400)]])->assertSessionHasNoErrors();

        $this->assertCount(2, $this->gallery());
        $this->get(route('catalog.asset', ['warung-galeri', 'galeri-1']))->assertNotFound();
        $this->post(route('site.publish'))->assertSessionHasNoErrors();
        $this->get(route('catalog.asset', ['warung-galeri', 'galeri-1']))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get(route('catalog.asset', ['warung-galeri', 'galeri-3']))->assertNotFound();
        $this->get(route('catalog.asset', ['warung-galeri', 'galeri-9']))->assertNotFound();
        $this->get(route('catalog.public', 'warung-galeri'))->assertOk()->assertSee('Galeri')->assertSee('galeri-2', false);
    }

    public function test_gallery_remove_and_limit(): void
    {
        $this->prepare();
        $this->saveSite(['gallery_files' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')]]);
        $paths = $this->gallery();

        $this->saveSite(['remove_gallery' => [0]])->assertSessionHasNoErrors();

        $this->assertSame([$paths[1]], $this->gallery());
        Storage::disk('local')->assertMissing($paths[0]);
        Storage::disk('local')->assertExists($paths[1]);
        $nine = array_map(fn ($i) => UploadedFile::fake()->image("p$i.jpg"), range(1, 9));
        $this->saveSite(['gallery_files' => $nine])->assertSessionHasErrors('gallery_files');
        $this->assertCount(1, $this->gallery());
    }

    public function test_visitor_report_is_stored_once_per_day_and_honeypot_is_ignored(): void
    {
        $this->prepare();
        $this->post('/logout');

        $this->post(route('catalog.report', 'warung-galeri'), ['reason' => 'penipuan', 'detail' => '<b>Barang tidak dikirim</b>', 'contact' => 'budi@contoh.id'])->assertRedirect(url('/toko/warung-galeri').'?dilapor=1');
        $this->post(route('catalog.report', 'warung-galeri'), ['reason' => 'lainnya'])->assertRedirect();
        $this->assertSame(1, DB::table('site_abuse_reports')->count());
        $row = DB::table('site_abuse_reports')->first();
        $this->assertSame('Barang tidak dikirim', $row->detail);
        $this->assertSame('new', $row->status);
        $this->assertStringNotContainsString('127.0.0.1', (string) $row->reporter_hash);

        DB::table('site_abuse_reports')->delete();
        $this->post(route('catalog.report', 'warung-galeri'), ['reason' => 'penipuan', 'website' => 'http://spam'])->assertRedirect();
        $this->assertSame(0, DB::table('site_abuse_reports')->count());
        $this->post(route('catalog.report', 'warung-galeri'), ['reason' => 'ngawur'])->assertRedirect(url('/toko/warung-galeri').'?dilapor=gagal');
        $this->assertSame(0, DB::table('site_abuse_reports')->count());
    }

    public function test_public_page_shows_report_form_but_preview_does_not(): void
    {
        $this->prepare();

        $this->get(route('catalog.public', 'warung-galeri'))->assertOk()->assertSee('Laporkan halaman ini')->assertSee('warung-galeri/lapor', false);
        $this->get(route('catalog.public', ['slug' => 'warung-galeri', 'dilapor' => 1]))->assertSee('laporan Anda sudah kami terima');
        $this->get(route('site.preview'))->assertOk()->assertDontSee('Laporkan halaman ini');
    }

    public function test_platform_admin_handles_report(): void
    {
        $this->prepare();
        $tenantId = (string) DB::table('tenants')->value('id');
        DB::table('site_abuse_reports')->insert(['id' => $id = (string) Str::uuid(), 'tenant_id' => $tenantId, 'reason' => 'meniru_merek', 'detail' => 'Meniru toko lain', 'reporter_hash' => 'x', 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
        $this->post('/logout');
        DB::table('users')->insert(['id' => (string) Str::uuid(), 'name' => 'Admin Platform', 'email' => 'admin@rkasir.test', 'password' => Hash::make('rahasia123'), 'status' => 'active', 'is_platform_admin' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->post('/login', ['identity' => 'admin@rkasir.test', 'password' => 'rahasia123'])->assertRedirect(route('platform.dashboard'));

        $this->get(route('platform.tickets.abuse'))->assertOk()->assertSee('Meniru merek atau usaha lain')->assertSee('Warung Galeri');
        $this->post(route('platform.tickets.abuse.update', $id), ['status' => 'actioned', 'admin_note' => 'Sudah diperingatkan'])->assertSessionHasNoErrors();

        $row = DB::table('site_abuse_reports')->first();
        $this->assertSame('actioned', $row->status);
        $this->assertNotNull($row->handled_at);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'platform.abuse_report_handled')->count());
    }
}
