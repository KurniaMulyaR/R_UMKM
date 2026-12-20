<?php

namespace Tests\Feature;

use App\Support\CustomDomains;
use App\Support\DnsLookup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CustomDomainTest extends TestCase
{
    use RefreshDatabase;

    private function prepare(string $plan = 'pro'): void
    {
        config(['rkasir.domain_target' => 'sites.rkasir.test', 'rkasir.domain_target_ips' => [], 'rkasir.domain_ask_token' => 'rahasia-ask']);
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Uji', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $unit = DB::table('units')->value('id');
        $this->post(route('products.store'), ['name' => 'Teh Botol', 'unit_id' => $unit, 'price' => 5000, 'cost_price' => 3111, 'initial_stock' => 10])->assertRedirect(route('products.index'));
        $teh = (string) DB::table('products')->where('name', 'Teh Botol')->value('id');
        $this->put(route('catalog.settings.update'), ['slug' => 'warung-uji', 'catalog_enabled' => 1, 'catalog_whatsapp' => '081234567890'])->assertSessionHasNoErrors();
        $this->post(route('catalog.settings.products'), ['visible' => [$teh]])->assertSessionHasNoErrors();
        DB::table('tenants')->update(['plan' => $plan]);
    }

    private function fakeDns(array $txt, array $cname): void
    {
        app()->instance(DnsLookup::class, new class($txt, $cname) extends DnsLookup
        {
            public function __construct(private array $txtRecords, private array $cnameRecords) {}

            public function txt(string $host): array
            {
                return $this->txtRecords;
            }

            public function cname(string $host): array
            {
                return $this->cnameRecords;
            }

            public function a(string $host): array
            {
                return [];
            }
        });
    }

    private function addDomain(string $domain = 'tokoku.test'): object
    {
        $this->post(route('site.domains.store'), ['domain' => $domain])->assertSessionHasNoErrors();

        return DB::table('custom_domains')->where('domain', $domain)->first();
    }

    public function test_free_plan_cannot_add_domain(): void
    {
        $this->prepare('free');
        $this->post(route('site.domains.store'), ['domain' => 'tokoku.test'])->assertSessionHasErrors('domain');
        $this->assertSame(0, DB::table('custom_domains')->count());
    }

    public function test_invalid_own_and_duplicate_domains_are_rejected(): void
    {
        $this->prepare();
        $this->post(route('site.domains.store'), ['domain' => 'bukan domain'])->assertSessionHasErrors('domain');
        $this->post(route('site.domains.store'), ['domain' => 'localhost'])->assertSessionHasErrors('domain');
        $this->addDomain();
        $this->post(route('site.domains.store'), ['domain' => 'https://TOKOKU.test/'])->assertSessionHasErrors('domain');
    }

    public function test_domain_goes_pending_verified_then_active(): void
    {
        $this->prepare();
        $domain = $this->addDomain();

        $this->fakeDns([], []);
        $this->post(route('site.domains.check', $domain->id))->assertSessionHasErrors('domain');
        $this->assertSame('pending', DB::table('custom_domains')->where('id', $domain->id)->value('status'));

        $this->fakeDns([$domain->verify_token], []);
        $this->post(route('site.domains.check', $domain->id))->assertSessionHasErrors('domain');
        $this->assertSame('verified', DB::table('custom_domains')->where('id', $domain->id)->value('status'));

        $this->fakeDns([$domain->verify_token], ['sites.rkasir.test']);
        $this->post(route('site.domains.check', $domain->id))->assertSessionHasNoErrors();
        $this->assertSame('active', DB::table('custom_domains')->where('id', $domain->id)->value('status'));
    }

    public function test_wrong_txt_value_never_verifies(): void
    {
        $this->prepare();
        $domain = $this->addDomain();
        $this->fakeDns(['token-orang-lain'], ['sites.rkasir.test']);
        $this->post(route('site.domains.check', $domain->id));
        $this->assertSame('pending', DB::table('custom_domains')->where('id', $domain->id)->value('status'));
    }

    public function test_active_domain_serves_store_at_root_and_unknown_host_does_not(): void
    {
        $this->prepare();
        $domain = $this->addDomain();
        $this->fakeDns([$domain->verify_token], ['sites.rkasir.test']);
        $this->post(route('site.domains.check', $domain->id));
        $teh = (string) DB::table('products')->where('name', 'Teh Botol')->value('id');
        $this->post('/logout');

        $this->get('http://tokoku.test/')->assertOk()->assertSee('Warung Uji')->assertSee('Teh Botol')->assertSee('https://tokoku.test', false);
        $this->get('http://tokoku.test/produk/'.$teh)->assertOk()->assertSee('wa.me/6281234567890');
        $this->get('http://tokoku.test/sitemap.xml')->assertOk()->assertSee('https://tokoku.test/produk/'.$teh, false);
        $this->get('http://tokoku.test/dashboard')->assertNotFound();
        $this->get('http://lain.test/')->assertRedirect();
    }

    public function test_downgraded_tenant_domain_stops_serving(): void
    {
        $this->prepare();
        $domain = $this->addDomain();
        $this->fakeDns([$domain->verify_token], ['sites.rkasir.test']);
        $this->post(route('site.domains.check', $domain->id));
        $this->post('/logout');
        $this->get('http://tokoku.test/')->assertOk();

        DB::table('tenants')->update(['plan' => 'free']);
        $this->assertNull(CustomDomains::tenantForHost('tokoku.test'));
        $this->get('http://tokoku.test/')->assertRedirect();
    }

    public function test_tls_ask_endpoint_requires_token_and_active_domain(): void
    {
        $this->prepare();
        $domain = $this->addDomain();
        $this->fakeDns([$domain->verify_token], ['sites.rkasir.test']);
        $this->post(route('site.domains.check', $domain->id));
        $this->post('/logout');

        $this->get('/internal/domain-allowed?domain=tokoku.test')->assertForbidden();
        $this->get('/internal/domain-allowed?domain=tokoku.test&token=salah')->assertForbidden();
        $this->get('/internal/domain-allowed?domain=tokoku.test&token=rahasia-ask')->assertOk();
        $this->get('/internal/domain-allowed?domain=asing.test&token=rahasia-ask')->assertNotFound();
    }

    public function test_free_subdomain_serves_store_when_base_domain_is_set(): void
    {
        $this->prepare('free');
        config(['rkasir.site_base_domain' => 'rkasir.test']);
        $this->post('/logout');
        $this->get('http://warung-uji.rkasir.test/')->assertOk()->assertSee('Warung Uji');
        $this->get('http://tidak-ada.rkasir.test/')->assertRedirect();
    }
}
