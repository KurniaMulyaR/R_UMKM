<?php

namespace Tests\Feature;

use App\Support\AiSeoSuggester;
use App\Support\SiteServices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SiteServicesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function prepare(bool $enableAi = true): string
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung SEO', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $unit = DB::table('units')->value('id');
        $this->post(route('products.store'), ['name' => 'Teh Botol', 'unit_id' => $unit, 'price' => 5000, 'cost_price' => 3111, 'initial_stock' => 10])->assertRedirect(route('products.index'));
        $teh = (string) DB::table('products')->where('name', 'Teh Botol')->value('id');
        $this->put(route('catalog.settings.update'), ['slug' => 'warung-seo', 'catalog_enabled' => 1, 'catalog_whatsapp' => '081234567890'])->assertSessionHasNoErrors();
        $this->post(route('catalog.settings.products'), ['visible' => [$teh]])->assertSessionHasNoErrors();
        if ($enableAi) {
            $this->put(route('ai.settings.save'), ['enabled' => 1, 'model' => 'claude-haiku-5-5', 'api_key' => 'sk-ant-test-key-1234567890abcd'])->assertSessionHasNoErrors();
        }

        return $teh;
    }

    /** @param  array<string, mixed>  $input */
    private function toolUse(array $input): array
    {
        return ['stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 150, 'output_tokens' => 80], 'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'saran_seo', 'input' => $input]]];
    }

    public function test_ai_suggestion_saves_nothing_until_owner_approves(): void
    {
        $teh = $this->prepare();
        Http::fake(['api.anthropic.com/*' => Http::response($this->toolUse(['slogan' => 'Minuman dan kebutuhan harian dekat rumah Anda', 'tentang' => str_repeat('Warung keluarga yang melayani tetangga sekitar. ', 3),
            'produk' => [['nomor' => 1, 'deskripsi' => '<b>Teh botol</b> dingin segar'], ['nomor' => 9, 'deskripsi' => 'tidak ada produknya']]]))]);

        $response = $this->post(route('site.services.suggest'));

        $response->assertRedirect()->assertSessionHas('seo_suggestion');
        $this->assertNull(DB::table('products')->where('id', $teh)->value('description'));
        $this->assertSame('seo_suggest', DB::table('ai_requests')->value('feature'));
        $suggestion = session('seo_suggestion');
        $this->assertCount(1, $suggestion['products']);
        $this->assertSame('Teh botol dingin segar', $suggestion['products'][0]['description']);
        $this->assertSame(['type' => 'tool', 'name' => 'saran_seo'], Http::recorded()[0][0]->data()['tool_choice']);

        $this->post(route('site.services.apply'), ['apply_tagline' => 1, 'tagline' => 'Slogan dari pemilik', 'products' => [['id' => $teh, 'apply' => 1, 'description' => 'Teh botol dingin']]])->assertSessionHasNoErrors();

        $this->assertSame('Teh botol dingin', DB::table('products')->where('id', $teh)->value('description'));
        $this->assertSame('Slogan dari pemilik', json_decode((string) DB::table('tenants')->value('settings'), true)['catalog_tagline']);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'site.seo_text_applied')->count());
    }

    public function test_apply_never_overwrites_existing_description_or_other_tenants_products(): void
    {
        $teh = $this->prepare();
        DB::table('products')->where('id', $teh)->update(['description' => 'Tulisan pemilik']);

        $this->post(route('site.services.apply'), ['products' => [['id' => $teh, 'apply' => 1, 'description' => 'Timpa'], ['id' => (string) Str::uuid(), 'apply' => 1, 'description' => 'Asing']]])->assertSessionHasNoErrors();

        $this->assertSame('Tulisan pemilik', DB::table('products')->where('id', $teh)->value('description'));
    }

    public function test_suggestion_requires_ai_and_respects_quota(): void
    {
        $this->prepare(false);
        Http::fake();
        $this->post(route('site.services.suggest'))->assertSessionHasErrors('ai');
        Http::assertNothingSent();

        $this->put(route('ai.settings.save'), ['enabled' => 1, 'model' => 'claude-haiku-5-5', 'api_key' => 'sk-ant-test-key-1234567890abcd']);
        config(['rkasir.ai_quota.free' => 0]);
        $this->post(route('site.services.suggest'))->assertSessionHasErrors('ai');
        Http::assertNothingSent();
    }

    public function test_sanitize_drops_unrequested_fields_and_strips_tags(): void
    {
        $products = collect([(object) ['id' => 'p1', 'name' => 'Teh']]);
        $result = AiSeoSuggester::sanitize(['slogan' => 'tidak diminta', 'tentang' => '<script>x</script>Tentang', 'produk' => [['nomor' => 1, 'deskripsi' => 'A'], ['nomor' => 1, 'deskripsi' => 'B']]], $products, false, true);

        $this->assertNull($result['tagline']);
        $this->assertSame('xTentang', $result['about']);
        $this->assertSame('A', $result['products'][0]['description']);
        $this->assertCount(1, $result['products']);
    }

    public function test_domain_purchase_request_encrypts_identity_and_validates_it(): void
    {
        $this->prepare(false);
        $payload = ['type' => 'domain_purchase', 'domain' => 'https://TokoSaya.com/', 'name' => 'Pemilik Uji', 'id_number' => '3201 0101 0101 0001', 'address' => 'Bekasi', 'phone' => '081234567890', 'consent' => 1];

        $this->post(route('site.services.request'), array_merge($payload, ['id_number' => '123']))->assertSessionHasErrors('id_number');
        $this->post(route('site.services.request'), array_diff_key($payload, ['consent' => 1]))->assertSessionHasErrors('consent');
        $this->post(route('site.services.request'), $payload)->assertSessionHasNoErrors();

        $row = DB::table('site_service_requests')->first();
        $this->assertSame('tokosaya.com', json_decode((string) $row->payload, true)['domain']);
        $this->assertStringNotContainsString('3201', (string) $row->payload);
        $this->assertStringNotContainsString('3201', (string) $row->identity_encrypted);
        $this->assertSame('3201010101010001', SiteServices::identity($row)['id_number']);
        $this->post(route('site.services.request'), $payload)->assertSessionHasErrors('type');
    }

    public function test_owner_can_cancel_new_request_and_identity_is_wiped(): void
    {
        $this->prepare(false);
        $this->post(route('site.services.request'), ['type' => 'domain_purchase', 'domain' => 'tokosaya.com', 'name' => 'A', 'id_number' => '3201010101010001', 'address' => 'x', 'phone' => '081', 'consent' => 1])->assertSessionHasNoErrors();
        $id = (string) DB::table('site_service_requests')->value('id');

        $this->post(route('site.services.cancel', $id))->assertSessionHasNoErrors();

        $row = DB::table('site_service_requests')->first();
        $this->assertSame('cancelled', $row->status);
        $this->assertNull($row->identity_encrypted);
    }

    public function test_seo_service_request_and_expiry_warning(): void
    {
        $this->prepare(false);
        Carbon::setTestNow('2026-12-30 09:00:00');
        $this->post(route('site.services.request'), ['type' => 'seo_setup', 'note' => '<i>Tolong</i> bantu'])->assertSessionHasNoErrors();
        $this->post(route('site.services.request'), ['type' => 'bukan_jenis'])->assertStatus(422);
        $this->assertSame('Tolong bantu', json_decode((string) DB::table('site_service_requests')->value('payload'), true)['note']);

        $tenantId = (string) DB::table('tenants')->value('id');
        $domainId = (string) Str::uuid();
        DB::table('custom_domains')->insert(['id' => $domainId, 'tenant_id' => $tenantId, 'domain' => 'tokoku.test', 'verify_token' => 'tok', 'created_at' => now(), 'updated_at' => now()]);
        $this->put(route('site.services.domain', $domainId), ['registrar' => 'Niagahoster', 'expires_on' => '2027-01-10'])->assertSessionHasNoErrors();

        $this->get(route('site.services'))->assertOk()->assertSee('kedaluwarsa pada 10 Jan 2027')->assertSee('warung-seo/sitemap.xml', false);
    }

    public function test_platform_completes_domain_purchase_and_wipes_identity(): void
    {
        $this->prepare(false);
        $this->post(route('site.services.request'), ['type' => 'domain_purchase', 'domain' => 'tokosaya.com', 'name' => 'Pemilik Uji', 'id_number' => '3201010101010001', 'address' => 'Bekasi', 'phone' => '081', 'consent' => 1])->assertSessionHasNoErrors();
        $id = (string) DB::table('site_service_requests')->value('id');
        $tenantId = (string) DB::table('tenants')->value('id');
        $this->post('/logout');

        $adminId = (string) Str::uuid();
        DB::table('users')->insert(['id' => $adminId, 'name' => 'Admin Platform', 'email' => 'admin@rkasir.test', 'password' => Hash::make('rahasia123'), 'status' => 'active', 'is_platform_admin' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->post('/login', ['identity' => 'admin@rkasir.test', 'password' => 'rahasia123'])->assertRedirect(route('platform.dashboard'));

        $this->get(route('platform.tickets.site-services'))->assertOk()->assertSee('Beli domain lewat R Kasir');
        $this->get(route('platform.tickets.site-services.show', $id))->assertOk()->assertSee('3201010101010001');
        $this->post(route('platform.tickets.site-services.update', $id), ['status' => 'done', 'quoted_price' => 250000, 'registrar' => 'Niagahoster', 'expires_on' => '2027-12-30'])->assertSessionHasNoErrors();

        $row = DB::table('site_service_requests')->first();
        $this->assertSame('done', $row->status);
        $this->assertNull($row->identity_encrypted);
        $this->assertSame(250000, (int) $row->quoted_price);
        $domain = DB::table('custom_domains')->where('domain', 'tokosaya.com')->first();
        $this->assertSame($tenantId, $domain->tenant_id);
        $this->assertSame('purchased', $domain->source);
        $this->assertSame('2027-12-30', substr((string) $domain->expires_on, 0, 10));
        $this->post(route('platform.tickets.site-services.update', $id), ['status' => 'in_progress'])->assertStatus(422);
    }
}
