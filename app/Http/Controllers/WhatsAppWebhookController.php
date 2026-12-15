<?php

namespace App\Http\Controllers;

use App\Support\InboxPhone;
use App\Support\InboxSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class WhatsAppWebhookController extends Controller
{
    /** Status order so a late "sent" callback never overwrites "read". */
    private const STATUS_RANK = ['received' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    /** Meta's one-time subscription check. */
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

    /** Receives messages and delivery statuses from the WhatsApp Cloud API. */
    public function receive(Request $request, string $tenantId): JsonResponse
    {
        $setting = InboxSettings::find($tenantId);
        $secret = $setting && $setting->app_secret ? Crypt::decryptString($setting->app_secret) : null;
        $signature = (string) $request->header('x-hub-signature-256', '');
        if (! $setting || ! $secret || ! hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $signature)) {
            return response()->json(['message' => 'Tanda tangan tidak valid.'], 401);
        }
        if (! $setting->is_active) {
            return response()->json(['message' => 'Tidak aktif.']);
        }

        $tenant = DB::table('tenants')->where('id', $tenantId)->first();
        $payload = $request->json()->all();
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);
                if (($value['metadata']['phone_number_id'] ?? null) !== $setting->phone_number_id) {
                    continue;
                }
                $names = [];
                foreach ((array) ($value['contacts'] ?? []) as $contact) {
                    $names[(string) ($contact['wa_id'] ?? '')] = $contact['profile']['name'] ?? null;
                }
                foreach ((array) ($value['messages'] ?? []) as $message) {
                    $this->storeInbound($tenant, $setting, (array) $message, $names);
                }
                foreach ((array) ($value['statuses'] ?? []) as $status) {
                    $this->applyStatus($tenantId, (array) $status);
                }
            }
        }

        return response()->json(['message' => 'OK']);
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<string, ?string>  $names
     */
    private function storeInbound(object $tenant, object $setting, array $message, array $names): void
    {
        $externalId = (string) ($message['id'] ?? '');
        $from = preg_replace('/\D+/', '', (string) ($message['from'] ?? '')) ?? '';
        if ($externalId === '' || $from === '') {
            return;
        }
        if (DB::table('inbox_messages')->where('tenant_id', $tenant->id)->where('external_id', $externalId)->exists()) {
            return;
        }
        [$type, $body] = $this->describe($message);
        $at = isset($message['timestamp']) && is_numeric($message['timestamp']) ? now()->setTimestamp((int) $message['timestamp']) : now();

        $conversationId = DB::transaction(function () use ($tenant, $from, $names, $externalId, $type, $body, $at): string {
            $conversation = DB::table('inbox_conversations')->where('tenant_id', $tenant->id)->where('channel', 'whatsapp')->where('contact_id', $from)->first();
            $name = $names[$from] ?? null;
            $customerId = $conversation->customer_id ?? $this->customerFor($tenant->id, $from, $name);
            $preview = Str::limit($body, 150, '…');
            if ($conversation) {
                DB::table('inbox_conversations')->where('id', $conversation->id)->update([
                    'contact_name' => $name ?: $conversation->contact_name, 'customer_id' => $customerId, 'status' => 'open',
                    'last_message_at' => $at, 'last_inbound_at' => $at,
                    'awaiting_reply_since' => $conversation->awaiting_reply_since ?? $at,
                    'unread_count' => $conversation->unread_count + 1, 'last_message_preview' => $preview, 'updated_at' => now(),
                ]);
                $id = $conversation->id;
            } else {
                $id = (string) Str::uuid();
                DB::table('inbox_conversations')->insert([
                    'id' => $id, 'tenant_id' => $tenant->id, 'channel' => 'whatsapp', 'contact_id' => $from, 'contact_name' => $name,
                    'customer_id' => $customerId, 'status' => 'open', 'last_message_at' => $at, 'last_inbound_at' => $at,
                    'awaiting_reply_since' => $at, 'unread_count' => 1, 'last_message_preview' => $preview, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('inbox_messages')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'conversation_id' => $id, 'direction' => 'in', 'type' => $type,
                'body' => $body, 'external_id' => $externalId, 'status' => 'received', 'created_at' => $at, 'updated_at' => now(),
            ]);

            return $id;
        });

        $this->autoReplyIfClosed($tenant, $setting, $conversationId, $from);
    }

    /** Sends the out-of-hours auto reply at most once every 12 hours per conversation. */
    private function autoReplyIfClosed(object $tenant, object $setting, string $conversationId, string $to): void
    {
        if (! $setting->auto_reply_enabled || ! $setting->auto_reply_text || InboxSettings::isOpen($setting, now($tenant->timezone))) {
            return;
        }
        $conversation = DB::table('inbox_conversations')->where('id', $conversationId)->first();
        if ($conversation->last_auto_reply_at && now()->subHours(12)->lessThan($conversation->last_auto_reply_at)) {
            return;
        }
        try {
            $externalId = InboxSettings::client($setting)->sendText($to, $setting->auto_reply_text);
        } catch (Throwable $exception) {
            Log::warning('Balasan otomatis WhatsApp gagal: '.$exception->getMessage());

            return;
        }
        DB::table('inbox_messages')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'conversation_id' => $conversationId, 'direction' => 'out', 'type' => 'text',
            'body' => $setting->auto_reply_text, 'external_id' => $externalId, 'status' => 'sent', 'is_auto' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('inbox_conversations')->where('id', $conversationId)->update(['last_auto_reply_at' => now(), 'updated_at' => now()]);
    }

    /** @param  array<string, mixed>  $status */
    private function applyStatus(string $tenantId, array $status): void
    {
        $externalId = (string) ($status['id'] ?? '');
        $new = (string) ($status['status'] ?? '');
        $message = DB::table('inbox_messages')->where('tenant_id', $tenantId)->where('external_id', $externalId)->where('direction', 'out')->first();
        if (! $message) {
            return;
        }
        if ($new === 'failed') {
            DB::table('inbox_messages')->where('id', $message->id)->update([
                'status' => 'failed', 'error' => Str::limit((string) ($status['errors'][0]['title'] ?? $status['errors'][0]['message'] ?? 'Gagal terkirim'), 250, ''), 'updated_at' => now(),
            ]);

            return;
        }
        if (isset(self::STATUS_RANK[$new]) && self::STATUS_RANK[$new] > (self::STATUS_RANK[$message->status] ?? 0)) {
            DB::table('inbox_messages')->where('id', $message->id)->update(['status' => $new, 'updated_at' => now()]);
        }
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array{0: string, 1: string}
     */
    private function describe(array $message): array
    {
        $type = (string) ($message['type'] ?? 'text');
        $caption = fn (string $key) => isset($message[$key]['caption']) ? ' '.$message[$key]['caption'] : '';

        return match ($type) {
            'text' => ['text', (string) ($message['text']['body'] ?? '')],
            'image' => ['image', '[Gambar]'.$caption('image')],
            'video' => ['video', '[Video]'.$caption('video')],
            'audio' => ['audio', '[Pesan suara]'],
            'document' => ['document', '[Dokumen '.($message['document']['filename'] ?? '').']'.$caption('document')],
            'sticker' => ['sticker', '[Stiker]'],
            'location' => ['location', '[Lokasi] '.trim(($message['location']['name'] ?? '').' '.($message['location']['latitude'] ?? '').','.($message['location']['longitude'] ?? ''), ' ,')],
            'button' => ['text', (string) ($message['button']['text'] ?? '[Tombol]')],
            'interactive' => ['text', (string) ($message['interactive']['button_reply']['title'] ?? $message['interactive']['list_reply']['title'] ?? '[Pilihan]')],
            default => [$type, '[Pesan '.$type.' belum didukung]'],
        };
    }

    /** Finds the customer by phone, or creates a contact for a first-time chatter. */
    private function customerFor(string $tenantId, string $waId, ?string $profileName): string
    {
        $existing = DB::table('customers')->where('tenant_id', $tenantId)->whereNull('deleted_at')->whereIn('phone', InboxPhone::variants($waId))->orderBy('created_at')->value('id');
        if ($existing) {
            return (string) $existing;
        }
        $id = (string) Str::uuid();
        DB::table('customers')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'name' => $profileName ?: '+'.$waId, 'phone' => InboxPhone::local($waId),
            'notes' => 'Dibuat otomatis dari WhatsApp', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }
}
