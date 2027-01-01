<?php

namespace Tests\Feature;

use App\Support\AiSettings;
use App\Support\PlatformAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlatformExtrasTest extends TestCase
{
    use RefreshDatabase;

    private string $tenantId = '';

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Panel', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->tenantId = (string) DB::table('tenants')->value('id');
        DB::table('users')->where('phone', '081234567890')->update(['is_platform_admin' => true]);
    }

    public function test_extra_ai_quota_raises_this_months_limit_and_is_audited(): void
    {
        $this->prepare();
        $tenant = DB::table('tenants')->where('id', $this->tenantId)->first();
        $before = AiSettings::quota($tenant);
        $this->post(route('platform.tenants.quota', $this->tenantId), ['extra' => 0, 'reason' => 'uji'])->assertSessionHasErrors(['extra', 'reason']);
        $this->post(route('platform.tenants.quota', $this->tenantId), ['extra' => 40, 'reason' => 'Toko aktif mencatat nota'])->assertSessionHasNoErrors();
        $this->assertSame($before + 40, AiSettings::quota($tenant));
        $this->assertSame(1, DB::table('audit_logs')->where('tenant_id', $this->tenantId)->where('action', 'platform.ai_quota_granted')->count());
        $this->assertSame(1, DB::table('platform_audit_chain')->where('action', 'platform.ai_quota_granted')->count());
    }

    public function test_quota_grant_from_another_month_does_not_count(): void
    {
        $this->prepare();
        DB::table('ai_quota_grants')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'period' => '2020-01', 'extra' => 999, 'reason' => 'lama', 'created_at' => now(), 'updated_at' => now()]);
        $tenant = DB::table('tenants')->where('id', $this->tenantId)->first();
        $this->assertSame((int) (config('rkasir.ai_quota')[$tenant->plan] ?? config('rkasir.ai_quota')['free']), AiSettings::quota($tenant));
    }

    public function test_audit_chain_detects_edited_or_deleted_rows(): void
    {
        $this->prepare();
        PlatformAudit::record('platform.uji_satu', $this->tenantId, ['reason' => 'a']);
        PlatformAudit::record('platform.uji_dua', $this->tenantId, ['reason' => 'b']);
        PlatformAudit::record('platform.uji_tiga', null, ['reason' => 'c']);
        $this->assertTrue(PlatformAudit::verify()['ok']);
        $second = (int) DB::table('platform_audit_chain')->where('action', 'platform.uji_dua')->value('id');
        DB::table('platform_audit_chain')->where('id', $second)->update(['detail' => '{"reason":"diubah"}']);
        $check = PlatformAudit::verify();
        $this->assertFalse($check['ok']);
        $this->assertSame($second, $check['broken_at']);
        $this->get(route('platform.security.audit'))->assertOk()->assertSee('Rantai putus');
    }

    public function test_alerts_are_raised_and_closed_automatically(): void
    {
        $this->prepare();
        $domainId = (string) Str::uuid();
        DB::table('custom_domains')->insert(['id' => $domainId, 'tenant_id' => $this->tenantId, 'domain' => 'warung-uji.test', 'verify_token' => 'tok', 'status' => 'active', 'expires_on' => now()->addDays(5)->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        $this->artisan('platform:alerts')->assertSuccessful();
        $this->assertSame(1, DB::table('platform_alerts')->whereNull('resolved_at')->where('kind', 'domain')->count());
        $this->get(route('platform.health.alerts'))->assertOk()->assertSee('warung-uji.test');
        $this->artisan('platform:alerts')->assertSuccessful();
        $this->assertSame(1, DB::table('platform_alerts')->count());
        DB::table('custom_domains')->where('id', $domainId)->update(['expires_on' => now()->addYear()->toDateString()]);
        $this->artisan('platform:alerts')->assertSuccessful();
        $this->assertSame(0, DB::table('platform_alerts')->whereNull('resolved_at')->count());
    }

    public function test_usage_page_lists_stores_with_ai_use_and_prices_only_when_configured(): void
    {
        $this->prepare();
        DB::table('ai_requests')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'feature' => 'assistant', 'question' => 'q', 'answer' => 'a', 'sources' => '[]', 'input_tokens' => 2000000, 'output_tokens' => 1000000, 'status' => 'ok', 'created_at' => now(), 'updated_at' => now()]);
        $this->get(route('platform.analytics.usage'))->assertOk()->assertSee('Warung Panel')->assertSee('2.000.000')->assertDontSee('PERKIRAAN BIAYA');
        config(['rkasir.ai_price_per_million_input_idr' => 1000, 'rkasir.ai_price_per_million_output_idr' => 5000]);
        $this->get(route('platform.analytics.usage'))->assertOk()->assertSee('PERKIRAAN BIAYA')->assertSee('Rp 7.000');
    }

    public function test_limited_log_export_is_csv_bounded_and_audited(): void
    {
        $this->prepare();
        \App\Support\IntegrationLog::record('claude', 'out', '/v1/messages', 200, null, 50);
        $this->post(route('platform.security.export'), ['type' => 'integration', 'days' => 120])->assertSessionHasErrors('days');
        $this->post(route('platform.security.export'), ['type' => 'rahasia', 'days' => 7])->assertSessionHasErrors('type');
        $csv = $this->post(route('platform.security.export'), ['type' => 'integration', 'days' => 7])->assertOk()->streamedContent();
        $this->assertStringContainsString('provider', $csv);
        $this->assertStringContainsString('/v1/messages', $csv);
        $this->assertSame(1, DB::table('platform_audit_chain')->where('action', 'platform.logs_exported')->count());
    }
}
