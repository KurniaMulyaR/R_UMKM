<?php

namespace App\Http\Controllers;

use App\Support\InboxIngest;
use App\Support\InboxSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Receives Instagram and Facebook Page events: direct messages and comments.
 */
class MetaWebhookController extends Controller
{
    private const ATTACHMENT_LABELS = ['image' => '[Gambar]', 'video' => '[Video]', 'audio' => '[Pesan suara]', 'file' => '[Berkas]'];

    public function verify(Request $request, string $tenantId): Response
    {
        $setting = InboxSettings::find($tenantId);
        $token = (string) ($request->query('hub_verify_token') ?? $request->query('hub.verify_token', ''));
        $mode = (string) ($request->query('hub_mode') ?? $request->query('hub.mode', ''));
        $challenge = (string) ($request->query('hub_challenge') ?? $request->query('hub.challenge', ''));
        if (! $setting || $mode !== 'subscribe' || ! hash_equals((string) $setting->verify_token, $token)) {
            return response('Token verifikasi tidak valid.', 403);
        }

        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request, string $tenantId): JsonResponse
    {
        $setting = InboxSettings::find($tenantId);
        $secret = $setting && $setting->app_secret ? Crypt::decryptString($setting->app_secret) : null;
        $signature = (string) $request->header('x-hub-signature-256', '');
        if (! $setting || ! $secret || ! hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $signature)) {
            return response()->json(['message' => 'Tanda tangan tidak valid.'], 401);
        }
        if (! $setting->meta_enabled) {
            return response()->json(['message' => 'Tidak aktif.']);
        }

        $tenant = DB::table('tenants')->where('id', $tenantId)->first();
        $payload = $request->json()->all();
        $instagram = ($payload['object'] ?? '') === 'instagram';
        $channel = $instagram ? 'instagram' : 'facebook';
        $assetId = (string) ($instagram ? $setting->ig_account_id : $setting->fb_page_id);
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            if ($assetId === '' || (string) ($entry['id'] ?? '') !== $assetId) {
                continue;
            }
            foreach ((array) ($entry['messaging'] ?? []) as $event) {
                $this->storeDirectMessage($tenant, $setting, $channel, $assetId, (array) $event);
            }
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $this->storeComment($tenant, $setting, $instagram, $assetId, (array) $change);
            }
        }

        return response()->json(['message' => 'OK']);
    }

    /** @param  array<string, mixed>  $event */
    private function storeDirectMessage(object $tenant, object $setting, string $channel, string $assetId, array $event): void
    {
        $senderId = (string) ($event['sender']['id'] ?? '');
        $message = (array) ($event['message'] ?? []);
        $mid = (string) ($message['mid'] ?? '');
        if ($senderId === '' || $mid === '' || $senderId === $assetId || ! empty($message['is_echo'])) {
            return;
        }
        $attachment = (array) ($message['attachments'][0] ?? []);
        $kind = (string) ($attachment['type'] ?? '');
        $url = $attachment['payload']['url'] ?? null;
        $text = trim((string) ($message['text'] ?? ''));
        $body = $text !== '' ? $text : (self::ATTACHMENT_LABELS[$kind] ?? '[Pesan '.($kind ?: 'tanpa teks').' belum didukung]');
        $known = DB::table('inbox_conversations')->where('tenant_id', $tenant->id)->where('channel', $channel)->where('contact_id', $senderId)->exists();

        InboxIngest::store($tenant, $setting, [
            'channel' => $channel, 'contact_id' => $senderId, 'contact_name' => $known ? null : $this->profileName($setting, $senderId, $channel === 'instagram' ? 'username' : 'name'),
            'external_id' => $mid, 'type' => $url ? ($kind === 'file' ? 'document' : $kind) : 'text', 'body' => $body,
            'at' => isset($event['timestamp']) && is_numeric($event['timestamp']) ? Carbon::createFromTimestampMs((int) $event['timestamp']) : now(),
            'media' => $url ? ['url' => (string) $url, 'mime' => null, 'name' => null] : null,
        ]);
    }

    /** @param  array<string, mixed>  $change */
    private function storeComment(object $tenant, object $setting, bool $instagram, string $assetId, array $change): void
    {
        $value = (array) ($change['value'] ?? []);
        if ($instagram && ($change['field'] ?? '') === 'comments') {
            $commentId = (string) ($value['id'] ?? '');
            $authorId = (string) ($value['from']['id'] ?? '');
            $name = $value['from']['username'] ?? null;
            $text = (string) ($value['text'] ?? '');
            $reference = (string) ($value['media']['id'] ?? '');
            $channel = 'ig_comment';
        } elseif (! $instagram && ($change['field'] ?? '') === 'feed' && ($value['item'] ?? '') === 'comment' && ($value['verb'] ?? '') === 'add') {
            $commentId = (string) ($value['comment_id'] ?? '');
            $authorId = (string) ($value['from']['id'] ?? '');
            $name = $value['from']['name'] ?? null;
            $text = (string) ($value['message'] ?? '');
            $reference = (string) ($value['post_id'] ?? '');
            $channel = 'fb_comment';
        } else {
            return;
        }
        if ($commentId === '' || $authorId === $assetId) {
            return;
        }

        InboxIngest::store($tenant, $setting, [
            'channel' => $channel, 'contact_id' => $commentId, 'contact_name' => $name, 'external_id' => $commentId, 'type' => 'comment',
            'body' => $text !== '' ? $text : '[Komentar tanpa teks]', 'at' => now(), 'reference_id' => $reference !== '' ? $reference : null,
        ]);
    }

    private function profileName(object $setting, string $senderId, string $field): ?string
    {
        if (! $setting->page_access_token) {
            return null;
        }

        return InboxSettings::meta($setting)->profileName($senderId, $field);
    }
}
