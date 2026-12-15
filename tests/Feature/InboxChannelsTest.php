<?php

namespace Tests\Feature;

use App\Mail\InboxDigestMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InboxChannelsTest extends TestCase
{
    use RefreshDatabase;

    private string $tenantId;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function prepare(array $overrides = []): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Kanal', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->tenantId = (string) DB::table('tenants')->value('id');
        $this->post(route('inbox.settings.save'), array_merge([
            'phone_number_id' => '1234567890', 'access_token' => 'TOKEN', 'app_secret' => 'sekret', 'is_active' => 1,
            'open_time' => '08:00', 'close_time' => '17:00', 'open_days' => [1, 2, 3, 4, 5, 6, 7], 'sla_minutes' => 15,
            'meta_enabled' => 1, 'page_access_token' => 'PAGETOKEN', 'fb_page_id' => '100200300', 'ig_account_id' => '17841400000',
        ], $overrides))->assertSessionHasNoErrors();
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00', 'Asia/Jakarta'));
        Http::fake([
            'api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'Halo Kak, stok gula tersedia.']]]),
            'graph.facebook.com/*/media' => Http::response(['id' => 'MEDIAOUT1']),
            'graph.facebook.com/*/MEDIAIN1' => Http::response(['url' => 'https://lookaside.fbsbx.com/file/1', 'mime_type' => 'image/jpeg']),
            'lookaside.fbsbx.com/*' => Http::response('BINARYIMG', 200, ['Content-Type' => 'image/jpeg']),
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid()]], 'message_id' => 'mid.'.uniqid(), 'id' => 'cmt.'.uniqid()]),
        ]);
    }

    /** @param  array<string, mixed>  $payload */
    private function signedPost(string $routeName, array $payload): \Illuminate\Testing\TestResponse
    {
        $json = json_encode($payload);

        return $this->call('POST', route($routeName, $this->tenantId), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $json, 'sekret'),
        ], $json);
    }

    /** @return array<string, mixed> */
    private function whatsappText(string $text, string $id = 'wamid.IN1'): array
    {
        return ['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => '1234567890'], 'contacts' => [['wa_id' => '6281234567890', 'profile' => ['name' => 'Budi']]],
            'messages' => [['id' => $id, 'from' => '6281234567890', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]];
    }

    /** @return array<string, mixed> */
    private function instagramDm(string $text = 'Halo IG', string $mid = 'm1', string $sender = 'IGSID1'): array
    {
        return ['object' => 'instagram', 'entry' => [['id' => '17841400000', 'messaging' => [[
            'sender' => ['id' => $sender], 'recipient' => ['id' => '17841400000'], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => $mid, 'text' => $text],
        ]]]]];
    }

    /** @return array<string, mixed> */
    private function facebookComment(string $text = 'Harga berapa?', string $commentId = '111_222'): array
    {
        return ['object' => 'page', 'entry' => [['id' => '100200300', 'changes' => [['field' => 'feed', 'value' => [
            'item' => 'comment', 'verb' => 'add', 'comment_id' => $commentId, 'post_id' => '111', 'from' => ['id' => 'U9', 'name' => 'Siti'], 'message' => $text,
        ]]]]]];
    }

    private function firstConversationId(): string
    {
        return (string) DB::table('inbox_conversations')->value('id');
    }

    public function test_owner_is_notified_by_template_once_within_the_interval(): void
    {
        $this->prepare(['owner_notify_enabled' => 1, 'owner_notify_phone' => '08111222333', 'owner_notify_template' => 'pesan_baru_masuk']);

        $this->signedPost('webhooks.whatsapp', $this->whatsappText('Halo, ada gula?', 'wamid.IN1'))->assertOk();
        $this->signedPost('webhooks.whatsapp', $this->whatsappText('Masih ada?', 'wamid.IN2'))->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['to'] === '628111222333' && $request['type'] === 'template' && $request['template']['name'] === 'pesan_baru_masuk'
            && str_contains($request['template']['components'][0]['parameters'][0]['text'], 'Budi'));
    }

    public function test_owner_notification_respects_keywords(): void
    {
        $this->prepare(['owner_notify_enabled' => 1, 'owner_notify_phone' => '08111222333', 'owner_notify_template' => 'pesan_baru_masuk', 'owner_notify_keywords' => 'harga, stok']);

        $this->signedPost('webhooks.whatsapp', $this->whatsappText('Terima kasih ya', 'wamid.IN1'))->assertOk();
        Http::assertNothingSent();

        $this->signedPost('webhooks.whatsapp', $this->whatsappText('Berapa HARGA gula?', 'wamid.IN2'))->assertOk();
        Http::assertSentCount(1);
    }

    public function test_hourly_digest_email_is_sent_only_when_something_needs_attention(): void
    {
        $this->prepare(['digest_enabled' => 1, 'digest_email' => 'pemilik@toko.test']);
        Mail::fake();

        $this->artisan('inbox:digest')->assertSuccessful();
        Mail::assertNothingSent();

        $this->signedPost('webhooks.whatsapp', $this->whatsappText('Halo'))->assertOk();
        $this->artisan('inbox:digest')->assertSuccessful();
        $this->artisan('inbox:digest')->assertSuccessful();

        Mail::assertSent(InboxDigestMail::class, 1);
        Mail::assertSent(InboxDigestMail::class, fn (InboxDigestMail $mail) => $mail->hasTo('pemilik@toko.test') && $mail->unread === 1);
    }

    public function test_instagram_dm_is_stored_and_replied_with_window_rules(): void
    {
        $this->prepare();

        $this->signedPost('webhooks.meta', $this->instagramDm())->assertOk();
        $conversation = DB::table('inbox_conversations')->first();
        $this->assertSame('instagram', $conversation->channel);
        $this->assertSame('IGSID1', $conversation->contact_id);
        $this->assertNotNull($conversation->customer_id);
        $id = $conversation->id;

        $this->post(route('inbox.send', $id), ['body' => 'Halo juga'])->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => str_contains($request->url(), '/17841400000/messages') && $request['recipient']['id'] === 'IGSID1'
            && $request['messaging_type'] === 'RESPONSE' && $request->hasHeader('Authorization', 'Bearer PAGETOKEN'));

        Carbon::setTestNow(now()->addHours(30));
        $this->post(route('inbox.send', $id), ['body' => 'Maaf telat'])->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => str_contains($request->url(), '/messages') && ($request['tag'] ?? null) === 'HUMAN_AGENT' && $request['messaging_type'] === 'MESSAGE_TAG');

        Carbon::setTestNow(now()->addDays(8));
        $this->post(route('inbox.send', $id), ['body' => 'Terlalu lama'])->assertSessionHasErrors('body');
        $this->assertSame(2, DB::table('inbox_messages')->where('direction', 'out')->count());
    }

    public function test_messages_sent_by_the_page_itself_are_ignored(): void
    {
        $this->prepare();

        $this->signedPost('webhooks.meta', $this->instagramDm('Gema pesan sendiri', 'm9', '17841400000'))->assertOk();

        $this->assertSame(0, DB::table('inbox_conversations')->count());
    }

    public function test_meta_webhook_rejects_bad_signature(): void
    {
        $this->prepare();
        $json = json_encode($this->instagramDm());

        $this->call('POST', route('webhooks.meta', $this->tenantId), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=salah'], $json)->assertStatus(401);

        $this->assertSame(0, DB::table('inbox_messages')->count());
    }

    public function test_facebook_comment_gets_public_reply_and_one_private_reply(): void
    {
        $this->prepare();

        $this->signedPost('webhooks.meta', $this->facebookComment())->assertOk();
        $conversation = DB::table('inbox_conversations')->first();
        $this->assertSame('fb_comment', $conversation->channel);
        $this->assertSame('111', $conversation->reference_id);
        $this->assertNull($conversation->customer_id);
        $id = $conversation->id;

        $this->post(route('inbox.send', $id), ['body' => 'Rp 15.000 ya Kak'])->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/111_222/comments') && $request['message'] === 'Rp 15.000 ya Kak');

        $this->post(route('inbox.private-reply', $id), ['body' => 'Kami kirim detailnya di sini'])->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/100200300/messages') && $request['recipient']['comment_id'] === '111_222');
        $this->post(route('inbox.private-reply', $id), ['body' => 'Kedua kali'])->assertSessionHasErrors('body');
    }

    public function test_instagram_comment_is_replied_under_the_comment(): void
    {
        $this->prepare();
        $payload = ['object' => 'instagram', 'entry' => [['id' => '17841400000', 'changes' => [['field' => 'comments', 'value' => [
            'id' => 'IGC1', 'text' => 'Ready kak?', 'from' => ['id' => 'IGU1', 'username' => 'siti_ig'], 'media' => ['id' => 'MEDIA9'],
        ]]]]]];

        $this->signedPost('webhooks.meta', $payload)->assertOk();
        $id = $this->firstConversationId();
        $this->assertSame('ig_comment', DB::table('inbox_conversations')->value('channel'));

        $this->post(route('inbox.send', $id), ['body' => 'Ready Kak'])->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/IGC1/replies'));
    }

    public function test_ai_suggestion_only_fills_the_reply_box(): void
    {
        $this->prepare(['ai_enabled' => 1, 'ai_api_key' => 'sk-ant-test']);
        $this->signedPost('webhooks.whatsapp', $this->whatsappText('Ada gula 1 kg?'))->assertOk();
        $id = $this->firstConversationId();

        $this->post(route('inbox.suggest', $id))->assertRedirect(route('inbox.index', ['c' => $id]))->assertSessionHas('_old_input.body', 'Halo Kak, stok gula tersedia.');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.anthropic.com/v1/messages') && $request->hasHeader('x-api-key', 'sk-ant-test') && str_contains($request['messages'][0]['content'], 'Ada gula 1 kg?'));
        $this->assertSame(0, DB::table('inbox_messages')->where('direction', 'out')->count());
    }

    public function test_ai_suggestion_is_refused_when_disabled(): void
    {
        $this->prepare();
        $this->signedPost('webhooks.whatsapp', $this->whatsappText('Halo'))->assertOk();

        $this->post(route('inbox.suggest', $this->firstConversationId()))->assertSessionHasErrors('body');
    }

    public function test_inbound_image_is_proxied_to_staff(): void
    {
        $this->prepare();
        $payload = ['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => '1234567890'], 'contacts' => [['wa_id' => '6281234567890', 'profile' => ['name' => 'Budi']]],
            'messages' => [['id' => 'wamid.IMG1', 'from' => '6281234567890', 'timestamp' => (string) now()->timestamp, 'type' => 'image', 'image' => ['id' => 'MEDIAIN1', 'mime_type' => 'image/jpeg', 'caption' => 'Bukti transfer']]],
        ]]]]]];

        $this->signedPost('webhooks.whatsapp', $payload)->assertOk();

        $message = DB::table('inbox_messages')->first();
        $this->assertSame('image', $message->type);
        $this->assertSame('MEDIAIN1', $message->media_id);
        $this->assertSame('[Gambar] Bukti transfer', $message->body);
        $response = $this->get(route('inbox.media', $message->id))->assertOk();
        $this->assertSame('BINARYIMG', $response->getContent());
        $this->assertStringContainsString('image/jpeg', (string) $response->headers->get('Content-Type'));
    }

    public function test_staff_can_send_a_document_on_whatsapp(): void
    {
        Storage::fake('local');
        $this->prepare();
        $this->signedPost('webhooks.whatsapp', $this->whatsappText('Kirim nota ya'))->assertOk();
        $id = $this->firstConversationId();

        $this->post(route('inbox.file', $id), ['file' => UploadedFile::fake()->create('nota.pdf', 20, 'application/pdf'), 'caption' => 'Ini notanya'])->assertSessionHasNoErrors();

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/1234567890/media'));
        Http::assertSent(fn ($request) => ($request['type'] ?? null) === 'document' && $request['document']['id'] === 'MEDIAOUT1' && $request['document']['caption'] === 'Ini notanya');
        $out = DB::table('inbox_messages')->where('direction', 'out')->first();
        $this->assertSame('document', $out->type);
        Storage::disk('local')->assertExists($out->media_path);
        $this->get(route('inbox.media', $out->id))->assertOk()->assertHeader('Content-Disposition');
    }

    public function test_product_search_needs_two_characters(): void
    {
        $this->prepare();

        $this->getJson(route('inbox.products', ['q' => 'g']))->assertOk()->assertExactJson([]);
        $this->getJson(route('inbox.products', ['q' => 'gula']))->assertOk()->assertExactJson([]);
    }
}
