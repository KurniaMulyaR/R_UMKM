<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InboxTest extends TestCase
{
    use RefreshDatabase;

    private string $tenantId;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function prepare(array $overrides = [], string $now = '2026-12-15 10:00'): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Inbox', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->tenantId = (string) DB::table('tenants')->value('id');
        $this->post(route('inbox.settings.save'), array_merge([
            'phone_number_id' => '1234567890', 'access_token' => 'TOKEN', 'app_secret' => 'sekret', 'is_active' => 1,
            'open_time' => '08:00', 'close_time' => '17:00', 'open_days' => [1, 2, 3, 4, 5, 6, 7], 'sla_minutes' => 15,
        ], $overrides))->assertSessionHasNoErrors();
        Carbon::setTestNow(Carbon::parse($now, 'Asia/Jakarta'));
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.OUT1']]])]);
    }

    /** @return array<string, mixed> */
    private function inboundPayload(string $text, string $id = 'wamid.IN1', string $from = '6281234567890', string $name = 'Budi'): array
    {
        return ['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => '1234567890'],
            'contacts' => [['wa_id' => $from, 'profile' => ['name' => $name]]],
            'messages' => [['id' => $id, 'from' => $from, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]];
    }

    /** @param  array<string, mixed>  $payload */
    private function webhook(array $payload, string $secret = 'sekret'): \Illuminate\Testing\TestResponse
    {
        $json = json_encode($payload);

        return $this->call('POST', route('webhooks.whatsapp', $this->tenantId), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $json, $secret),
        ], $json);
    }

    private function conversationId(): string
    {
        return (string) DB::table('inbox_conversations')->value('id');
    }

    public function test_webhook_verification_checks_the_token(): void
    {
        $this->prepare();
        $token = DB::table('whatsapp_settings')->value('verify_token');

        $this->get(route('webhooks.whatsapp.verify', $this->tenantId).'?hub.mode=subscribe&hub.verify_token='.$token.'&hub.challenge=12345')
            ->assertOk()->assertSee('12345');
        $this->get(route('webhooks.whatsapp.verify', $this->tenantId).'?hub.mode=subscribe&hub.verify_token=salah&hub.challenge=12345')->assertForbidden();
    }

    public function test_webhook_rejects_bad_signature_and_stores_nothing(): void
    {
        $this->prepare();

        $this->webhook($this->inboundPayload('Halo'), 'rahasia-lain')->assertStatus(401);

        $this->assertSame(0, DB::table('inbox_messages')->count());
    }

    public function test_inbound_message_creates_conversation_and_customer_once(): void
    {
        $this->prepare();
        $payload = $this->inboundPayload('Halo, ada stok gula?');

        $this->webhook($payload)->assertOk();
        $this->webhook($payload)->assertOk();

        $this->assertSame(1, DB::table('inbox_messages')->count());
        $conversation = DB::table('inbox_conversations')->first();
        $this->assertSame(1, (int) $conversation->unread_count);
        $this->assertSame('open', $conversation->status);
        $this->assertNotNull($conversation->awaiting_reply_since);
        $customer = DB::table('customers')->where('id', $conversation->customer_id)->first();
        $this->assertSame('Budi', $customer->name);
        $this->assertSame('081234567890', $customer->phone);
        $this->assertSame(1, DB::table('customers')->count());
    }

    public function test_inbound_message_matches_an_existing_customer_by_phone(): void
    {
        $this->prepare();
        $this->post(route('customers.store'), ['name' => 'Pak Budi Langganan', 'phone' => '0812-3456-7890'])->assertSessionHasNoErrors();
        $existingId = (string) DB::table('customers')->value('id');

        $this->webhook($this->inboundPayload('Pesan baru'))->assertOk();

        $this->assertSame($existingId, DB::table('inbox_conversations')->value('customer_id'));
        $this->assertSame(1, DB::table('customers')->count());
    }

    public function test_reply_is_sent_recorded_and_clears_waiting_state(): void
    {
        $this->prepare();
        $this->webhook($this->inboundPayload('Halo'))->assertOk();
        $id = $this->conversationId();

        $this->get(route('inbox.index', ['c' => $id]))->assertOk()->assertSee('Halo');
        $this->assertSame(0, (int) DB::table('inbox_conversations')->value('unread_count'));

        $this->post(route('inbox.send', $id), ['body' => 'Halo Kak Budi'])->assertRedirect(route('inbox.index', ['c' => $id]));

        Http::assertSent(fn ($request) => str_contains($request->url(), '/1234567890/messages')
            && $request['to'] === '6281234567890' && $request['text']['body'] === 'Halo Kak Budi' && $request->hasHeader('Authorization', 'Bearer TOKEN'));
        $out = DB::table('inbox_messages')->where('direction', 'out')->first();
        $this->assertSame('wamid.OUT1', $out->external_id);
        $conversation = DB::table('inbox_conversations')->first();
        $this->assertNull($conversation->awaiting_reply_since);
        $this->assertNotNull($conversation->assigned_user_id);
    }

    public function test_free_text_is_blocked_after_24_hours_but_template_is_allowed(): void
    {
        $this->prepare();
        $this->webhook($this->inboundPayload('Halo'))->assertOk();
        $id = $this->conversationId();
        Carbon::setTestNow(now()->addHours(25));

        $this->post(route('inbox.send', $id), ['body' => 'Telat balas'])->assertSessionHasErrors('body');
        Http::assertNothingSent();

        $this->post(route('inbox.template', $id), ['template_name' => 'pengingat_pesanan', 'language' => 'id', 'parameters' => "Budi\nINV-001"])->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => $request['type'] === 'template' && $request['template']['name'] === 'pengingat_pesanan'
            && $request['template']['language']['code'] === 'id' && $request['template']['components'][0]['parameters'][1]['text'] === 'INV-001');
        $this->assertSame(1, DB::table('inbox_messages')->where('direction', 'out')->where('type', 'template')->count());
    }

    public function test_delivery_statuses_only_move_forward(): void
    {
        $this->prepare();
        $this->webhook($this->inboundPayload('Halo'))->assertOk();
        $this->post(route('inbox.send', $this->conversationId()), ['body' => 'Balasan'])->assertSessionHasNoErrors();
        $statusPayload = fn (string $status, array $extra = []) => ['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => '1234567890'], 'statuses' => [array_merge(['id' => 'wamid.OUT1', 'status' => $status], $extra)],
        ]]]]]];

        $this->webhook($statusPayload('read'))->assertOk();
        $this->webhook($statusPayload('delivered'))->assertOk();
        $this->assertSame('read', DB::table('inbox_messages')->where('direction', 'out')->value('status'));

        $this->webhook($statusPayload('failed', ['errors' => [['title' => 'Nomor tidak terdaftar']]]))->assertOk();
        $this->assertSame('failed', DB::table('inbox_messages')->where('direction', 'out')->value('status'));
        $this->assertSame('Nomor tidak terdaftar', DB::table('inbox_messages')->where('direction', 'out')->value('error'));
    }

    public function test_auto_reply_is_sent_once_outside_opening_hours(): void
    {
        $this->prepare(['auto_reply_enabled' => 1, 'auto_reply_text' => 'Kami sedang tutup, dibalas besok pagi.'], '2026-12-15 22:00');

        $this->webhook($this->inboundPayload('Malam', 'wamid.IN1'))->assertOk();
        $this->webhook($this->inboundPayload('Masih ada?', 'wamid.IN2'))->assertOk();

        Http::assertSentCount(1);
        $auto = DB::table('inbox_messages')->where('is_auto', true)->first();
        $this->assertSame('Kami sedang tutup, dibalas besok pagi.', $auto->body);
        $this->assertNotNull(DB::table('inbox_conversations')->value('awaiting_reply_since'));
    }

    public function test_no_auto_reply_during_opening_hours(): void
    {
        $this->prepare(['auto_reply_enabled' => 1, 'auto_reply_text' => 'Kami sedang tutup.'], '2026-12-15 10:00');

        $this->webhook($this->inboundPayload('Siang'))->assertOk();

        Http::assertNothingSent();
    }

    public function test_chat_waiting_longer_than_sla_is_flagged_and_counted(): void
    {
        $this->prepare();
        $this->webhook($this->inboundPayload('Halo?'))->assertOk();

        $this->get(route('inbox.index'))->assertOk()->assertDontSee('Terlambat dibalas');

        Carbon::setTestNow(now()->addMinutes(30));
        $this->get(route('inbox.index'))->assertOk()->assertSee('Terlambat dibalas');
        $this->getJson(route('inbox.poll'))->assertOk()->assertJson(['unread' => 1, 'overdue' => 1]);
    }

    public function test_assign_label_resolve_and_reopen(): void
    {
        $this->prepare();
        $this->webhook($this->inboundPayload('Halo'))->assertOk();
        $id = $this->conversationId();
        $ownerId = (string) DB::table('users')->value('id');

        $this->post(route('inbox.assign', $id), ['assigned_user_id' => $ownerId])->assertSessionHasNoErrors();
        $this->post(route('inbox.label', $id), ['label' => 'komplain'])->assertSessionHasNoErrors();
        $this->post(route('inbox.resolve', $id))->assertRedirect(route('inbox.index'));
        $conversation = DB::table('inbox_conversations')->first();
        $this->assertSame($ownerId, $conversation->assigned_user_id);
        $this->assertSame('komplain', $conversation->label);
        $this->assertSame('resolved', $conversation->status);
        $this->assertNull($conversation->awaiting_reply_since);

        $this->webhook($this->inboundPayload('Masih ada masalah', 'wamid.IN2'))->assertOk();
        $this->assertSame('open', DB::table('inbox_conversations')->value('status'));
    }

    public function test_quick_replies_are_managed_and_offered_in_chat(): void
    {
        $this->prepare();
        $this->post(route('inbox.quick-replies.store'), ['title' => 'Jam buka', 'body' => 'Halo {nama}, kami buka jam 8 pagi.'])->assertSessionHasNoErrors();
        $this->webhook($this->inboundPayload('Buka jam berapa?'))->assertOk();

        $this->get(route('inbox.index', ['c' => $this->conversationId()]))->assertOk()->assertSee('Halo Budi, kami buka jam 8 pagi.', false);

        $this->delete(route('inbox.quick-replies.destroy', DB::table('inbox_quick_replies')->value('id')))->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('inbox_quick_replies')->count());
    }
}
