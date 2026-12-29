<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AssetServiceReminderTest extends TestCase
{
    use RefreshDatabase;

    private string $assetId;

    private string $employeeId;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function prepare(?string $employeePhone = '081298765432'): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Pengingat', 'business_type' => 'other',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('inbox.settings.save'), [
            'phone_number_id' => '1234567890', 'access_token' => 'TOKEN', 'app_secret' => 'sekret', 'is_active' => 1, 'reminder_enabled' => 1,
            'open_time' => '08:00', 'close_time' => '17:00', 'open_days' => [1, 2, 3, 4, 5, 6, 7], 'sla_minutes' => 15, 'reminder_send_hour' => 8,
        ])->assertSessionHasNoErrors();
        $this->employeeId = (string) Str::uuid();
        DB::table('employees')->insert(['id' => $this->employeeId, 'tenant_id' => DB::table('tenants')->value('id'), 'name' => 'Sari Karyawan', 'phone' => $employeePhone, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->post(route('assets.store'), ['quick' => 1, 'name' => 'Freezer', 'purchase_date' => now()->subMonths(3)->toDateString(), 'purchase_cost' => 6000000, 'responsible_employee_id' => $this->employeeId])->assertSessionHasNoErrors();
        $this->assetId = (string) DB::table('business_assets')->value('id');
        Carbon::setTestNow(Carbon::parse('2026-12-19 09:00', 'Asia/Jakarta'));
        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]])]);
    }

    private function dueOn(string $date): void
    {
        DB::table('business_assets')->where('id', $this->assetId)->update(['next_maintenance_due' => $date]);
    }

    public function test_service_reminder_goes_to_responsible_employee_once_per_schedule_date_and_kind(): void
    {
        $this->prepare();
        $this->dueOn('2026-12-20');

        $this->artisan('reminders:send')->assertSuccessful();
        $this->artisan('reminders:send')->assertSuccessful();
        $this->assertSame(1, DB::table('reminder_logs')->where('type', 'asset')->where('status', 'sent')->count());
        $this->assertSame(1, DB::table('inbox_messages')->where('type', 'template')->where('body', 'like', '%pengingat_servis_aset%')->count());

        $this->dueOn('2026-12-19');
        $this->artisan('reminders:send')->assertSuccessful();
        $this->assertSame(2, DB::table('reminder_logs')->where('type', 'asset')->count());
    }

    public function test_no_reminder_without_employee_phone_or_far_future_due_date(): void
    {
        $this->prepare(null);
        $this->dueOn('2026-12-20');
        $this->artisan('reminders:send')->assertSuccessful();
        $this->assertSame(0, DB::table('reminder_logs')->where('type', 'asset')->count());

        DB::table('employees')->update(['phone' => '081298765432']);
        $this->dueOn('2027-03-01');
        $this->artisan('reminders:send')->assertSuccessful();
        $this->assertSame(0, DB::table('reminder_logs')->where('type', 'asset')->count());
    }

    public function test_manual_reminder_button_sends_or_explains_what_is_missing(): void
    {
        $this->prepare();
        $this->post(route('assets.remind-whatsapp', $this->assetId))->assertSessionHasErrors('phone');

        $this->dueOn('2026-12-22');
        $this->post(route('assets.remind-whatsapp', $this->assetId))->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('inbox_messages')->where('type', 'template')->count());

        DB::table('business_assets')->where('id', $this->assetId)->update(['responsible_employee_id' => null]);
        $this->post(route('assets.remind-whatsapp', $this->assetId))->assertSessionHasErrors('phone');
    }

    public function test_warranty_tax_and_permit_dates_trigger_one_reminder_each(): void
    {
        $this->prepare();
        DB::table('business_assets')->where('id', $this->assetId)->update(['warranty_until' => '2026-12-25', 'vehicle_tax_due' => '2026-12-19', 'vehicle_permit_due' => '2027-06-01']);

        $this->artisan('reminders:send')->assertSuccessful();
        $this->artisan('reminders:send')->assertSuccessful();

        $this->assertSame(2, DB::table('reminder_logs')->where('type', 'asset')->where('status', 'sent')->count());
        $this->assertSame(2, DB::table('inbox_messages')->where('type', 'template')->where('body', 'like', '%pengingat_dokumen_aset%')->count());
    }
}
