<?php

namespace Tests\Feature;

use App\Support\IntegrationLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class IntegrationLogRegionTest extends TestCase
{
    use RefreshDatabase;

    private string $tenantId = '';

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Wilayah', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->tenantId = (string) DB::table('tenants')->value('id');
        DB::table('users')->where('phone', '081234567890')->update(['is_platform_admin' => true]);
    }

    public function test_outbound_calls_are_logged_without_query_tokens_or_bodies(): void
    {
        $this->prepare();
        Http::fake(['api.anthropic.com/*' => Http::response(['ok' => true], 200), 'api.xendit.co/*' => Http::response(['error' => 'x'], 500), 'example.com/*' => Http::response('x')]);
        Http::withHeaders(['x-api-key' => 'sk-rahasia'])->post('https://api.anthropic.com/v1/messages?key=abc', ['secret' => 'isi-rahasia']);
        Http::post('https://api.xendit.co/qr_codes', []);
        Http::get('https://example.com/bebas');
        $this->assertSame(2, DB::table('integration_logs')->count());
        $claude = DB::table('integration_logs')->where('provider', 'claude')->first();
        $this->assertSame('out', $claude->direction);
        $this->assertSame('/v1/messages', $claude->endpoint);
        $this->assertTrue((bool) $claude->ok);
        $xendit = DB::table('integration_logs')->where('provider', 'xendit')->first();
        $this->assertFalse((bool) $xendit->ok);
        $this->assertSame(500, (int) $xendit->status_code);
        $dump = json_encode(DB::table('integration_logs')->get());
        $this->assertStringNotContainsString('sk-rahasia', $dump);
        $this->assertStringNotContainsString('isi-rahasia', $dump);
    }

    public function test_inbound_webhook_is_logged_with_provider_and_status(): void
    {
        $this->prepare();
        $this->post('/webhooks/whatsapp/'.Str::uuid(), ['entry' => []]);
        $row = DB::table('integration_logs')->where('provider', 'whatsapp')->first();
        $this->assertNotNull($row);
        $this->assertSame('in', $row->direction);
        $this->assertNotNull($row->status_code);
    }

    public function test_clean_path_drops_query_and_id_like_segments(): void
    {
        $this->assertSame('/v1/qr/{id}/status', IntegrationLog::cleanPath('/v1/qr/'.str_repeat('a1', 16).'/status?token=zzz'));
        $this->assertSame('/v1/messages', IntegrationLog::cleanPath('/v1/messages?x=1'));
    }

    public function test_page_lists_logs_and_failure_spike_raises_alert(): void
    {
        $this->prepare();
        for ($i = 0; $i < 12; $i++) {
            IntegrationLog::record('claude', 'out', '/v1/messages', 529, 'HTTP 529', 120);
        }
        $this->get(route('platform.health.integrations', ['failed' => 1]))->assertOk()->assertSee('/v1/messages')->assertSee('Claude AI');
        $this->artisan('platform:alerts')->assertSuccessful();
        $this->assertSame(1, DB::table('platform_alerts')->where('kind', 'integration')->where('severity', 'danger')->whereNull('resolved_at')->count());
    }

    public function test_old_logs_are_pruned_by_alert_command(): void
    {
        $this->prepare();
        DB::table('integration_logs')->insert(['id' => (string) Str::uuid(), 'provider' => 'meta', 'direction' => 'out', 'endpoint' => '/x', 'ok' => true, 'duration_ms' => 1, 'created_at' => now()->subDays(45)]);
        $this->artisan('platform:alerts')->assertSuccessful();
        $this->assertSame(0, DB::table('integration_logs')->where('provider', 'meta')->count());
    }

    public function test_province_is_saved_validated_and_counted_on_region_page(): void
    {
        $this->prepare();
        $base = ['name' => 'Warung Wilayah', 'timezone' => 'Asia/Jakarta', 'receipt_width' => 80];
        $this->put(route('settings.update'), $base + ['province' => 'Planet Mars'])->assertSessionHasErrors('province');
        $this->put(route('settings.update'), $base + ['province' => 'Jawa Barat'])->assertSessionHasNoErrors();
        $this->assertSame('Jawa Barat', DB::table('tenants')->value('province'));
        $this->get(route('platform.analytics.regions'))->assertOk()->assertSee('Jawa Barat');
    }
}
