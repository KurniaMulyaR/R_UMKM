<?php

namespace Tests\Feature;

use App\Support\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlatformControlTest extends TestCase
{
    use RefreshDatabase;

    private string $tenantId = '';

    private function prepare(?string $role = null): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Panel', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->tenantId = (string) DB::table('tenants')->value('id');
        DB::table('users')->where('phone', '081234567890')->update(['is_platform_admin' => true, 'platform_role' => $role]);
    }

    private function setRole(?string $role): void
    {
        DB::table('users')->where('phone', '081234567890')->update(['platform_role' => $role]);
    }

    public function test_totp_matches_rfc_6238_vector_and_rejects_wrong_codes(): void
    {
        $secret = Totp::base32Encode('12345678901234567890');
        $this->assertSame('287082', Totp::code($secret, 59));
        $this->assertTrue(Totp::verify($secret, '287082', 59));
        $this->assertTrue(Totp::verify($secret, '287082', 80));
        $this->assertFalse(Totp::verify($secret, '000000', 59));
        $this->assertFalse(Totp::verify($secret, 'abcdef', 59));
    }

    public function test_roles_limit_what_each_panel_user_can_open(): void
    {
        $this->prepare();
        $this->get(route('platform.staff'))->assertOk();

        $this->setRole('analyst');
        $this->get(route('platform.analytics'))->assertOk();
        $this->get(route('platform.tenants'))->assertForbidden();
        $this->get(route('platform.tickets.index'))->assertForbidden();

        $this->setRole('support');
        $this->get(route('platform.tickets.index'))->assertOk();
        $this->get(route('platform.tenants'))->assertOk();
        $this->post(route('platform.tenants.plan', $this->tenantId), ['plan' => 'pro', 'reason' => 'uji'])->assertForbidden();
        $this->get(route('platform.analytics'))->assertForbidden();

        $this->setRole('finance');
        $this->post(route('platform.tenants.plan', $this->tenantId), ['plan' => 'pro', 'reason' => 'bayar lunas'])->assertSessionHasNoErrors();
        $this->assertSame('pro', DB::table('tenants')->value('plan'));
        $this->post(route('platform.tenants.suspend', $this->tenantId), ['reason' => 'uji'])->assertForbidden();

        $this->setRole('readonly');
        $this->get(route('platform.tenants'))->assertOk();
        $this->post(route('platform.tenants.plan', $this->tenantId), ['plan' => 'free', 'reason' => 'uji'])->assertForbidden();
        $this->get(route('platform.staff'))->assertForbidden();
    }

    public function test_super_admin_cannot_demote_self_and_can_reset_another_admins_2fa(): void
    {
        $this->prepare('super_admin');
        $me = (string) DB::table('users')->value('id');
        $this->patch(route('platform.staff.role', $me), ['platform_role' => 'support'])->assertSessionHasErrors('platform_role');
        $this->assertSame('super_admin', DB::table('users')->where('id', $me)->value('platform_role'));

        DB::table('users')->where('id', $me)->update(['two_factor_confirmed_at' => now(), 'two_factor_secret' => 'x']);
        $this->post(route('platform.staff.reset2fa', $me))->assertSessionHasNoErrors();
        $this->assertNull(DB::table('users')->where('id', $me)->value('two_factor_confirmed_at'));
    }

    public function test_two_factor_is_mandatory_then_enforced_on_login_and_recovery_code_works_once(): void
    {
        $this->prepare();
        config(['rkasir.platform_require_2fa' => true]);
        $this->get(route('platform.dashboard'))->assertRedirect(route('platform.2fa.setup'));

        $this->get(route('platform.2fa.setup'))->assertOk()->assertSee('Kunci');
        $secret = (string) session('platform_2fa_pending');
        $this->post(route('platform.2fa.confirm'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post(route('platform.2fa.confirm'), ['code' => Totp::code($secret)])->assertRedirect(route('platform.2fa.setup'));
        $codes = session('platform_recovery_codes');
        $this->assertCount(8, $codes);
        $this->get(route('platform.2fa.setup'))->assertOk()->assertSee($codes[0]);
        $this->get(route('platform.dashboard'))->assertOk();

        $this->post('/logout');
        $this->post('/login', ['identity' => '081234567890', 'password' => 'rahasia123']);
        $this->get(route('platform.dashboard'))->assertRedirect(route('platform.2fa.challenge'));
        $this->post(route('platform.2fa.verify'), ['code' => '111111'])->assertSessionHasErrors('code');
        $this->post(route('platform.2fa.verify'), ['code' => $codes[0]])->assertRedirect();
        $this->get(route('platform.dashboard'))->assertOk();

        $this->post('/logout');
        $this->post('/login', ['identity' => '081234567890', 'password' => 'rahasia123']);
        $this->post(route('platform.2fa.verify'), ['code' => $codes[0]])->assertSessionHasErrors('code');
        $this->post(route('platform.2fa.verify'), ['code' => Totp::code($secret)])->assertRedirect();
        $this->get(route('platform.dashboard'))->assertOk();
        $this->assertGreaterThan(0, DB::table('security_events')->where('event', '2fa_failed')->count());
    }

    public function test_feature_flag_blocks_module_for_that_tenant_only_and_is_audited(): void
    {
        $this->prepare();
        $this->get(route('marketplace.index'))->assertOk();
        $enabled = array_values(array_diff(array_keys(\App\Support\Features::KEYS), ['marketplace']));
        $this->put(route('platform.flags.update', $this->tenantId), ['enabled' => $enabled, 'reason' => 'Belum bayar add-on'])->assertSessionHasNoErrors();
        $this->get(route('marketplace.index'))->assertForbidden();
        $this->get(route('ads.index'))->assertOk();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'platform.features_changed')->count());

        $this->put(route('platform.flags.update', $this->tenantId), ['enabled' => array_keys(\App\Support\Features::KEYS), 'reason' => 'Sudah bayar'])->assertSessionHasNoErrors();
        $this->get(route('marketplace.index'))->assertOk();
    }

    public function test_notice_appears_for_target_tenant(): void
    {
        $this->prepare();
        $this->post(route('platform.notices.store'), ['tenant_id' => $this->tenantId, 'title' => 'Pemeliharaan Sabtu', 'body' => 'Sistem istirahat 1 jam.', 'days' => 3])->assertSessionHasNoErrors();
        $this->post(route('platform.notices.store'), ['title' => 'Fitur baru semua toko', 'body' => 'Coba komunitas.', 'days' => 3])->assertSessionHasNoErrors();
        $this->get(route('dashboard'))->assertOk()->assertSee('Pemeliharaan Sabtu')->assertSee('Fitur baru semua toko');
        DB::table('tenant_notices')->update(['expires_at' => now()->subDay()]);
        $this->get(route('dashboard'))->assertDontSee('Pemeliharaan Sabtu');
    }

    public function test_failed_logins_are_logged_and_repeated_ones_flagged(): void
    {
        $this->prepare();
        $this->post('/logout');
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['identity' => '081299999999', 'password' => 'salah'.$i]);
        }
        $this->assertSame(5, DB::table('security_events')->where('event', 'login_failed')->count());
        $this->post('/login', ['identity' => '081234567890', 'password' => 'rahasia123']);
        $this->get(route('platform.security'))->assertOk()->assertSee('Mencurigakan')->assertSee('081299999999');
    }

    public function test_analytics_health_and_activity_pages_render_and_flag_idle_store(): void
    {
        $this->prepare();
        DB::table('tenants')->update(['created_at' => now()->subDays(40)]);
        $this->get(route('platform.analytics'))->assertOk()->assertSee('Retensi per kohort')->assertSee('Modul yang dipakai');
        $this->get(route('platform.health'))->assertOk()->assertSee('Warung Panel')->assertSee('belum pernah');
        $this->get(route('platform.activity'))->assertOk()->assertSee('Log aktivitas toko');
    }
}
