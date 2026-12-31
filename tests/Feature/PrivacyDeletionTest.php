<?php

namespace Tests\Feature;

use App\Mail\DataBreachNoticeMail;
use App\Support\TenantDataExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PrivacyDeletionTest extends TestCase
{
    use RefreshDatabase;

    private string $tenantId = '';

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Privasi', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->tenantId = (string) DB::table('tenants')->value('id');
        DB::table('users')->where('phone', '081234567890')->update(['is_platform_admin' => true, 'email' => 'owner@example.test']);
    }

    public function test_public_request_form_stores_request_with_due_date_and_validates(): void
    {
        $this->get(route('privacy.request'))->assertOk();
        $this->post(route('privacy.request.store'), ['requester_name' => 'A', 'kind' => 'bogus', 'details' => 'x'])->assertSessionHasErrors(['requester_contact', 'kind', 'details']);
        $this->post(route('privacy.request.store'), ['requester_name' => 'Budi', 'requester_contact' => 'budi@example.test', 'kind' => 'deletion', 'details' => 'Mohon hapus data saya di toko X.'])->assertSessionHasNoErrors();
        $row = DB::table('data_subject_requests')->first();
        $this->assertSame('received', $row->status);
        $this->assertTrue(\Illuminate\Support\Carbon::parse($row->due_at)->greaterThan(now()->addDays(10)));
    }

    public function test_panel_updates_request_status(): void
    {
        $this->prepare();
        $this->post(route('privacy.request.store'), ['requester_name' => 'Budi', 'requester_contact' => 'budi@example.test', 'kind' => 'access', 'details' => 'Mohon kirim salinan data saya.']);
        $id = (string) DB::table('data_subject_requests')->value('id');
        $this->patch(route('platform.privacy.requests.update', $id), ['status' => 'done', 'handler_note' => 'Sudah dikirim'])->assertSessionHasNoErrors();
        $row = DB::table('data_subject_requests')->first();
        $this->assertSame('done', $row->status);
        $this->assertNotNull($row->closed_at);
    }

    public function test_breach_has_72_hour_deadline_notifies_owners_once_and_raises_alert(): void
    {
        $this->prepare();
        Mail::fake();
        $detected = now('Asia/Jakarta')->subHours(60)->format('Y-m-d\TH:i');
        $this->post(route('platform.privacy.breaches.store'), ['title' => 'Ekspor tak sengaja terbuka', 'description' => 'Berkas ekspor sempat dapat diakses publik selama dua jam.', 'detected_at' => $detected])->assertSessionHasNoErrors();
        $incident = DB::table('data_breach_incidents')->first();
        $this->assertEqualsWithDelta(72 * 3600, \Illuminate\Support\Carbon::parse($incident->notify_deadline_at)->diffInSeconds(\Illuminate\Support\Carbon::parse($incident->detected_at)), 5);
        $this->artisan('platform:alerts')->assertSuccessful();
        $this->assertSame(1, DB::table('platform_alerts')->where('kind', 'breach')->whereNull('resolved_at')->count());
        $this->post(route('platform.privacy.breaches.notify', $incident->id))->assertSessionHasNoErrors();
        Mail::assertSent(DataBreachNoticeMail::class, 1);
        $this->post(route('platform.privacy.breaches.notify', $incident->id))->assertNotFound();
        $this->artisan('platform:alerts')->assertSuccessful();
        $this->assertSame(0, DB::table('platform_alerts')->where('kind', 'breach')->whereNull('resolved_at')->count());
    }

    public function test_export_contains_store_data_and_hides_secrets(): void
    {
        $this->prepare();
        $json = $this->post(route('platform.tenants.export', $this->tenantId))->assertOk()->streamedContent();
        $data = json_decode($json, true);
        $this->assertIsArray($data);
        $this->assertSame('Warung Privasi', $data['tenant']['name']);
        $this->assertArrayHasKey('outlets', $data['tables']);
        $this->assertStringNotContainsString((string) DB::table('users')->value('password'), $json);
        $masked = TenantDataExport::mask(['name' => 'x', 'access_token' => 'abc', 'api_key' => 'k', 'password_hash' => 'p']);
        $this->assertSame('x', $masked['name']);
        $this->assertSame('[disembunyikan]', $masked['access_token']);
        $this->assertSame('[disembunyikan]', $masked['api_key']);
        $this->assertSame('[disembunyikan]', $masked['password_hash']);
    }

    public function test_deletion_needs_exact_name_then_waits_and_can_be_cancelled(): void
    {
        $this->prepare();
        $this->post(route('platform.tenants.deletion', $this->tenantId), ['confirm_name' => 'warung', 'reason' => 'Permintaan pemilik toko'])->assertSessionHasErrors('confirm_name');
        $this->assertNull(DB::table('tenants')->value('deletion_scheduled_at'));
        $this->post(route('platform.tenants.deletion', $this->tenantId), ['confirm_name' => 'Warung Privasi', 'reason' => 'Permintaan pemilik toko'])->assertSessionHasNoErrors();
        $tenant = DB::table('tenants')->first();
        $this->assertSame('suspended', $tenant->status);
        $this->assertNotNull($tenant->deletion_scheduled_at);
        $this->artisan('tenants:purge')->assertSuccessful();
        $this->assertSame(1, DB::table('tenants')->count());
        $this->post(route('platform.tenants.deletion.cancel', $this->tenantId))->assertSessionHasNoErrors();
        $tenant = DB::table('tenants')->first();
        $this->assertSame('active', $tenant->status);
        $this->assertNull($tenant->deletion_scheduled_at);
    }

    public function test_purge_removes_store_and_its_files_only_after_grace_period(): void
    {
        $this->prepare();
        Storage::fake('local');
        Storage::disk('local')->put('site/'.$this->tenantId.'/logo.webp', 'x');
        DB::table('tenants')->update(['deletion_scheduled_at' => now()->subMinute(), 'deletion_reason' => 'uji']);
        $this->artisan('tenants:purge')->assertSuccessful();
        $this->assertSame(0, DB::table('tenants')->count());
        $this->assertSame(0, DB::table('outlets')->where('tenant_id', $this->tenantId)->count());
        Storage::disk('local')->assertMissing('site/'.$this->tenantId.'/logo.webp');
        $this->assertSame(1, DB::table('platform_audit_chain')->where('action', 'platform.tenant_purged')->count());
    }
}
