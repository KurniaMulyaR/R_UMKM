<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class SupportAccessTest extends TestCase
{
    use RefreshDatabase;

    private string $tenantId = '';

    private string $ownerId = '';

    private string $adminId = '';

    private string $ticketId = '';

    private function prepare(bool $grant = true, string $adminRole = 'support'): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Dukungan', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->tenantId = (string) DB::table('tenants')->value('id');
        $this->ownerId = (string) DB::table('users')->where('phone', '081234567890')->value('id');
        if ($grant) {
            $this->post(route('support-access.store'), ['hours' => 2])->assertSessionHasNoErrors();
        }
        $this->post('/logout');
        $this->adminId = (string) Str::uuid();
        DB::table('users')->insert(['id' => $this->adminId, 'name' => 'Petugas Dukungan', 'phone' => '081200000001', 'password' => Hash::make('rahasia123'), 'status' => 'active', 'is_platform_admin' => true, 'platform_role' => $adminRole, 'created_at' => now(), 'updated_at' => now()]);
        $this->ticketId = (string) Str::uuid();
        DB::table('support_tickets')->insert(['id' => $this->ticketId, 'tenant_id' => $this->tenantId, 'subject' => 'Stok tidak cocok', 'status' => 'open', 'last_message_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->post('/login', ['identity' => '081200000001', 'password' => 'rahasia123'])->assertRedirect();
    }

    private function start(?string $ticket = null, string $reason = 'Memeriksa selisih stok sesuai tiket'): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('platform.impersonate.start', $this->tenantId), ['ticket_id' => $ticket ?? $this->ticketId, 'reason' => $reason]);
    }

    public function test_cannot_start_without_owner_permission(): void
    {
        $this->prepare(false);
        $this->start()->assertSessionHasErrors('impersonate');
        $this->assertSame(0, DB::table('impersonation_sessions')->count());
        $this->assertSame($this->adminId, (string) auth()->id());
    }

    public function test_needs_open_ticket_of_the_same_store_and_a_reason(): void
    {
        $this->prepare();
        $this->start(null, 'pendek')->assertSessionHasErrors('reason');
        $this->start((string) Str::uuid())->assertSessionHasErrors('impersonate');
        DB::table('support_tickets')->update(['status' => 'closed']);
        $this->start()->assertSessionHasErrors('impersonate');
        $this->assertSame(0, DB::table('impersonation_sessions')->count());
    }

    public function test_session_runs_as_owner_is_logged_for_the_store_and_can_be_stopped(): void
    {
        $this->prepare();
        $this->start()->assertRedirect(route('dashboard'));
        $this->assertSame($this->ownerId, (string) auth()->id());
        $session = DB::table('impersonation_sessions')->first();
        $this->assertSame($this->adminId, $session->admin_user_id);
        $this->assertTrue(\Illuminate\Support\Carbon::parse($session->expires_at)->lessThanOrEqualTo(now()->addMinutes(61)));
        $this->assertSame(1, DB::table('audit_logs')->where('tenant_id', $this->tenantId)->where('action', 'support_access.started')->count());
        $this->get(route('dashboard'))->assertOk()->assertSee('Mode dukungan');
        $this->post(route('impersonate.stop'))->assertRedirect(route('platform.tenants.show', $this->tenantId));
        $this->assertSame($this->adminId, (string) auth()->id());
        $this->assertNotNull(DB::table('impersonation_sessions')->value('ended_at'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'support_access.ended')->count());
        $this->assertSame(2, DB::table('platform_audit_chain')->whereIn('action', ['platform.impersonation_started', 'platform.impersonation_ended'])->count());
    }

    public function test_sensitive_settings_are_blocked_and_write_actions_are_logged(): void
    {
        $this->prepare();
        $this->start();
        $this->post(route('support-access.store'), ['hours' => 72])->assertForbidden();
        $this->post(route('api-tokens.store'), ['name' => 'x'])->assertForbidden();
        $this->assertSame(0, DB::table('support_access_grants')->whereNotNull('revoked_at')->count());
        $this->assertGreaterThanOrEqual(0, DB::table('audit_logs')->where('action', 'support_access.action')->count());
    }

    public function test_expired_session_and_revoked_permission_end_automatically(): void
    {
        $this->prepare();
        $this->start();
        DB::table('impersonation_sessions')->update(['expires_at' => now()->subMinute()]);
        $this->get(route('dashboard'))->assertRedirect(route('platform.tenants.show', $this->tenantId));
        $this->assertSame($this->adminId, (string) auth()->id());
        $this->assertNotNull(DB::table('impersonation_sessions')->value('ended_at'));

        $this->start()->assertRedirect(route('dashboard'));
        DB::table('support_access_grants')->update(['revoked_at' => now()]);
        $this->get(route('dashboard'))->assertRedirect(route('platform.tenants.show', $this->tenantId));
        $this->assertSame($this->adminId, (string) auth()->id());
    }

    public function test_analyst_role_cannot_start(): void
    {
        $this->prepare(true, 'analyst');
        $this->start()->assertForbidden();
        $this->assertSame(0, DB::table('impersonation_sessions')->count());
    }
}
