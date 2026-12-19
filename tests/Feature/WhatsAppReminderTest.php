<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class WhatsAppReminderTest extends TestCase
{
    use RefreshDatabase;

    private string $tenantId;

    private string $customerId;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function prepare(array $overrides = []): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Pengingat', 'business_type' => 'other',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->tenantId = (string) DB::table('tenants')->value('id');
        $this->post(route('inbox.settings.save'), array_merge([
            'phone_number_id' => '1234567890', 'access_token' => 'TOKEN', 'app_secret' => 'sekret', 'is_active' => 1,
            'open_time' => '08:00', 'close_time' => '17:00', 'open_days' => [1, 2, 3, 4, 5, 6, 7], 'sla_minutes' => 15,
        ], $overrides))->assertSessionHasNoErrors();
        $this->post(route('customers.store'), ['name' => 'Pak Budi Santoso', 'phone' => '081234567890'])->assertSessionHasNoErrors();
        $this->customerId = (string) DB::table('customers')->value('id');
        Carbon::setTestNow(Carbon::parse('2026-12-19 09:00', 'Asia/Jakarta'));
        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]])]);
    }

    private function contract(array $schedules): string
    {
        $contractId = (string) Str::uuid();
        DB::table('installment_contracts')->insert([
            'id' => $contractId, 'tenant_id' => $this->tenantId, 'outlet_id' => DB::table('outlets')->value('id'), 'contract_number' => 'CIC-0001', 'status' => 'active',
            'customer_id' => $this->customerId, 'cash_price' => 5000000, 'down_payment' => 0, 'financed_amount' => 5000000, 'tenor_months' => 5, 'margin_rate_year' => 12,
            'margin_total' => 250000, 'total_payable' => 5250000, 'first_due_date' => '2026-12-15', 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($schedules as $sequence => $schedule) {
            DB::table('installment_schedules')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'contract_id' => $contractId, 'sequence' => $sequence, 'due_date' => $schedule['due'],
                'principal_amount' => 1000000, 'margin_amount' => 50000, 'amount' => 1050000, 'paid_amount' => 0, 'status' => 'pending', 'late_reason' => $schedule['late_reason'] ?? null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $contractId;
    }

    private function rental(string $number, string $status, string $dueAt): void
    {
        DB::table('rentals')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'outlet_id' => DB::table('outlets')->value('id'), 'rental_number' => $number, 'status' => $status,
            'customer_id' => $this->customerId, 'renter_name' => 'Pak Budi Santoso', 'renter_phone' => '081234567890', 'starts_at' => '2026-12-15 10:00:00', 'due_at' => $dueAt,
            'created_by_user_id' => DB::table('users')->value('id'), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function templateRequests(): array
    {
        return Http::recorded()->map(fn ($pair) => $pair[0])->filter(fn ($request) => ($request['type'] ?? null) === 'template')->values()->all();
    }

    public function test_manual_installment_reminder_uses_the_template_and_logs_everywhere(): void
    {
        $this->prepare();
        $contractId = $this->contract([3 => ['due' => '2026-12-21']]);
        $scheduleId = (string) DB::table('installment_schedules')->value('id');

        $this->post(route('installments.remind-whatsapp', [$contractId, $scheduleId]))->assertRedirect(route('installments.show', $contractId))->assertSessionHas('success');

        Http::assertSent(fn ($request) => $request['to'] === '6281234567890' && $request['template']['name'] === 'pengingat_cicilan' && $request['template']['language']['code'] === 'id'
            && collect($request['template']['components'][0]['parameters'])->pluck('text')->all() === ['Pak', 'Toko Pengingat', '3', 'CIC-0001', 'Rp 1.050.000', 'jatuh tempo pada 21/12/2026']);
        $this->assertSame(1, DB::table('installment_communications')->where('channel', 'whatsapp')->count());
        $conversation = DB::table('inbox_conversations')->first();
        $this->assertSame($this->customerId, $conversation->customer_id);
        $this->assertSame('resolved', $conversation->status);
        $this->assertSame('template', DB::table('inbox_messages')->value('type'));
    }

    public function test_reminder_is_blocked_for_customers_who_opted_out(): void
    {
        $this->prepare();
        $contractId = $this->contract([1 => ['due' => '2026-12-21']]);
        DB::table('customers')->update(['reminders_opt_out' => true]);

        $this->post(route('installments.remind-whatsapp', [$contractId, DB::table('installment_schedules')->value('id')]))->assertSessionHasErrors('phone');

        Http::assertNothingSent();
    }

    public function test_stop_and_mulai_keywords_toggle_reminders(): void
    {
        $this->prepare();
        $inbound = fn (string $text, string $id) => ['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => '1234567890'], 'contacts' => [['wa_id' => '6281234567890', 'profile' => ['name' => 'Budi']]],
            'messages' => [['id' => $id, 'from' => '6281234567890', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]];
        $post = function (array $payload) {
            $json = json_encode($payload);

            return $this->call('POST', route('webhooks.whatsapp', $this->tenantId), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $json, 'sekret')], $json);
        };

        $post($inbound('STOP', 'wamid.S1'))->assertOk();
        $this->assertTrue((bool) DB::table('customers')->where('id', $this->customerId)->value('reminders_opt_out'));
        Http::assertSent(fn ($request) => ($request['type'] ?? null) === 'text' && str_contains($request['text']['body'], 'tidak akan menerima pengingat'));
        $this->assertSame('resolved', DB::table('inbox_conversations')->value('status'));

        $post($inbound('mulai', 'wamid.S2'))->assertOk();
        $this->assertFalse((bool) DB::table('customers')->where('id', $this->customerId)->value('reminders_opt_out'));
    }

    public function test_daily_command_sends_each_installment_reminder_once(): void
    {
        $this->prepare(['reminder_enabled' => 1]);
        $this->contract([
            1 => ['due' => '2026-12-15'],
            2 => ['due' => '2026-12-19'],
            3 => ['due' => '2026-12-21'],
            4 => ['due' => '2026-12-25'],
            5 => ['due' => '2026-12-21', 'late_reason' => 'unable'],
            6 => ['due' => '2026-12-18'],
        ]);

        $this->artisan('reminders:send')->assertSuccessful();
        $this->artisan('reminders:send')->assertSuccessful();

        $this->assertCount(3, $this->templateRequests());
        $this->assertSame(3, DB::table('reminder_logs')->where('status', 'sent')->count());
        $this->assertEqualsCanonicalizing(['overdue', 'due', 'before'], DB::table('reminder_logs')->pluck('kind')->all());
        $this->assertSame(3, DB::table('installment_communications')->where('channel', 'whatsapp')->count());
    }

    public function test_daily_command_waits_for_the_send_hour(): void
    {
        $this->prepare(['reminder_enabled' => 1, 'reminder_send_hour' => 10]);
        $this->contract([1 => ['due' => '2026-12-19']]);

        $this->artisan('reminders:send')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_daily_command_reminds_active_rentals_only(): void
    {
        $this->prepare(['reminder_enabled' => 1]);
        $this->rental('SWA-1', 'active', '2026-12-20 10:00:00');
        $this->rental('SWA-2', 'active', '2026-12-18 10:00:00');
        $this->rental('SWA-3', 'active', '2026-12-25 10:00:00');
        $this->rental('SWA-4', 'completed', '2026-12-19 10:00:00');

        $this->artisan('reminders:send')->assertSuccessful();
        $this->artisan('reminders:send')->assertSuccessful();

        $requests = $this->templateRequests();
        $this->assertCount(2, $requests);
        $numbers = collect($requests)->map(fn ($request) => $request['template']['components'][0]['parameters'][3]['text'])->sort()->values()->all();
        $this->assertSame(['SWA-1', 'SWA-2'], $numbers);
        $this->assertEqualsCanonicalizing(['before', 'overdue'], DB::table('reminder_logs')->where('type', 'rental')->pluck('kind')->all());
    }

    public function test_manual_rental_reminder_works_and_nothing_is_sent_when_disabled(): void
    {
        $this->prepare();
        $this->rental('SWA-1', 'active', '2026-12-19 15:00:00');
        $rentalId = (string) DB::table('rentals')->value('id');

        $this->artisan('reminders:send')->assertSuccessful();
        Http::assertNothingSent();

        $this->post(route('rentals.remind', $rentalId))->assertRedirect(route('rentals.show', $rentalId))->assertSessionHas('success');
        Http::assertSent(fn ($request) => $request['template']['name'] === 'pengingat_sewa'
            && $request['template']['components'][0]['parameters'][4]['text'] === 'jatuh tempo hari ini pukul 15:00');
    }
}
