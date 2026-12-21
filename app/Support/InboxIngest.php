<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Channel-neutral storage of an inbound customer message: conversation, message, contact, auto reply and owner notice.
 */
class InboxIngest
{
    /**
     * @param  array{channel: string, contact_id: string, contact_name: ?string, external_id: string, type: string, body: string, at: Carbon, reference_id?: ?string, media?: ?array{id?: ?string, url?: ?string, mime?: ?string, name?: ?string}}  $message
     */
    public static function store(object $tenant, object $setting, array $message): ?string
    {
        if (DB::table('inbox_messages')->where('tenant_id', $tenant->id)->where('external_id', $message['external_id'])->exists()) {
            return null;
        }
        $media = $message['media'] ?? null;
        $channel = $message['channel'];
        $at = $message['at'];

        $conversationId = DB::transaction(function () use ($tenant, $message, $media, $channel, $at): string {
            $conversation = DB::table('inbox_conversations')->where('tenant_id', $tenant->id)->where('channel', $channel)->where('contact_id', $message['contact_id'])->first();
            $name = $message['contact_name'];
            $customerId = $conversation->customer_id ?? self::customerFor($tenant->id, $channel, $message['contact_id'], $name);
            $preview = Str::limit($message['body'], 150, '…');
            if ($conversation) {
                DB::table('inbox_conversations')->where('id', $conversation->id)->update([
                    'contact_name' => $name ?: $conversation->contact_name, 'customer_id' => $customerId, 'status' => 'open',
                    'last_message_at' => $at, 'last_inbound_at' => $at, 'awaiting_reply_since' => $conversation->awaiting_reply_since ?? $at,
                    'unread_count' => $conversation->unread_count + 1, 'last_message_preview' => $preview, 'updated_at' => now(),
                ]);
                $id = $conversation->id;
            } else {
                $id = (string) Str::uuid();
                DB::table('inbox_conversations')->insert([
                    'id' => $id, 'tenant_id' => $tenant->id, 'channel' => $channel, 'contact_id' => $message['contact_id'], 'contact_name' => $name,
                    'customer_id' => $customerId, 'status' => 'open', 'reference_id' => $message['reference_id'] ?? null, 'last_message_at' => $at,
                    'last_inbound_at' => $at, 'awaiting_reply_since' => $at, 'unread_count' => 1, 'last_message_preview' => $preview, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('inbox_messages')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'conversation_id' => $id, 'direction' => 'in', 'type' => $message['type'], 'body' => $message['body'],
                'external_id' => $message['external_id'], 'status' => 'received', 'media_id' => $media['id'] ?? null, 'media_url' => $media['url'] ?? null,
                'media_mime' => $media['mime'] ?? null, 'media_name' => $media['name'] ?? null, 'created_at' => $at, 'updated_at' => now(),
            ]);

            return $id;
        });

        if ($channel === 'whatsapp' && self::handleReminderKeyword($tenant, $setting, $conversationId, $message['body'])) {
            return $conversationId;
        }
        if (! in_array($channel, InboxSettings::COMMENT_CHANNELS, true)) {
            self::autoReplyIfClosed($tenant, $setting, $conversationId);
        }
        $label = DB::table('inbox_conversations')->where('id', $conversationId)->value('contact_name') ?: '+'.$message['contact_id'];
        InboxNotifier::inbound($setting, (string) $label, $message['body'], $message['contact_id']);

        return $conversationId;
    }

    /**
     * "STOP" / "MULAI" switch automatic reminders off and on for that customer. Returns true when the message was such a keyword,
     * in which case it is answered and closed without notifying the owner.
     */
    private static function handleReminderKeyword(object $tenant, object $setting, string $conversationId, string $body): bool
    {
        $word = mb_strtolower(trim($body));
        $optOut = in_array($word, ['stop', 'berhenti', 'berhenti kirim'], true);
        if (! $optOut && $word !== 'mulai') {
            return false;
        }
        $conversation = DB::table('inbox_conversations')->where('id', $conversationId)->first();
        if (! $conversation->customer_id) {
            return false;
        }
        DB::table('customers')->where('id', $conversation->customer_id)->update(['reminders_opt_out' => $optOut, 'updated_at' => now()]);
        $reply = $optOut
            ? 'Baik, Anda tidak akan menerima pengingat otomatis lagi dari '.$tenant->name.'. Balas MULAI jika ingin menerimanya kembali.'
            : 'Terima kasih, pengingat dari '.$tenant->name.' akan dikirim lagi sesuai jadwal.';
        try {
            $externalId = InboxSender::sendText($setting, $conversation, $reply);
            DB::table('inbox_messages')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'conversation_id' => $conversationId, 'direction' => 'out', 'type' => 'text', 'body' => $reply,
                'external_id' => $externalId, 'status' => 'sent', 'is_auto' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            Log::warning('Konfirmasi berhenti pengingat gagal: '.$exception->getMessage());
        }
        DB::table('inbox_conversations')->where('id', $conversationId)->update(['status' => 'resolved', 'awaiting_reply_since' => null, 'unread_count' => 0, 'updated_at' => now()]);

        return true;
    }

    /** Sends the out-of-hours auto reply at most once every 12 hours per conversation. */
    private static function autoReplyIfClosed(object $tenant, object $setting, string $conversationId): void
    {
        if (! $setting->auto_reply_enabled || ! $setting->auto_reply_text || InboxSettings::isOpen($setting, now($tenant->timezone))) {
            return;
        }
        $conversation = DB::table('inbox_conversations')->where('id', $conversationId)->first();
        if (! InboxSettings::channelReady($setting, $conversation->channel) || ($conversation->last_auto_reply_at && now()->subHours(12)->lessThan($conversation->last_auto_reply_at))) {
            return;
        }
        try {
            $externalId = InboxSender::sendText($setting, $conversation, $setting->auto_reply_text);
        } catch (Throwable $exception) {
            Log::warning('Balasan otomatis gagal: '.$exception->getMessage());

            return;
        }
        DB::table('inbox_messages')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'conversation_id' => $conversationId, 'direction' => 'out', 'type' => 'text',
            'body' => $setting->auto_reply_text, 'external_id' => $externalId, 'status' => 'sent', 'is_auto' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('inbox_conversations')->where('id', $conversationId)->update(['last_auto_reply_at' => now(), 'updated_at' => now()]);
    }

    /** Finds the customer (WhatsApp: by phone) or creates a contact for a first-time chatter. Comments get none. */
    private static function customerFor(string $tenantId, string $channel, string $contactId, ?string $profileName): ?string
    {
        if (in_array($channel, InboxSettings::COMMENT_CHANNELS, true)) {
            return null;
        }
        if ($channel === 'whatsapp') {
            $phoneVariants = array_values(array_filter(InboxPhone::variants($contactId), fn ($phone) => ! str_starts_with($phone, '+')));
            $normalisedPhone = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), '-', ''), ' ', ''), '(', ''), ')', '')";
            $existing = $phoneVariants === [] ? null : DB::table('customers')->where('tenant_id', $tenantId)->whereNull('deleted_at')
                ->whereRaw($normalisedPhone.' IN ('.implode(', ', array_fill(0, count($phoneVariants), '?')).')', $phoneVariants)
                ->orderBy('created_at')->value('id');
            if ($existing) {
                return (string) $existing;
            }
        }
        $id = (string) Str::uuid();
        DB::table('customers')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'name' => $profileName ?: ($channel === 'whatsapp' ? '+'.$contactId : 'Pengguna '.InboxSettings::CHANNELS[$channel].' '.substr($contactId, -4)),
            'phone' => $channel === 'whatsapp' ? InboxPhone::local($contactId) : null,
            'notes' => 'Dibuat otomatis dari '.InboxSettings::CHANNELS[$channel], 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }
}
