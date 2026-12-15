<?php

namespace App\Support;

use App\Services\ClaudeClient;
use App\Services\MetaClient;
use App\Services\WhatsAppClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class InboxSettings
{
    public const LABELS = ['tanya_harga' => 'Tanya harga', 'pesanan' => 'Pesanan', 'komplain' => 'Komplain', 'lainnya' => 'Lainnya'];

    /** Free-form replies are only allowed this many hours after the customer's last message. */
    public const WINDOW_HOURS = 24;

    /** Instagram and Messenger allow a human agent to answer up to this many days after the customer's last message. */
    public const HUMAN_AGENT_DAYS = 7;

    public const CHANNELS = ['whatsapp' => 'WhatsApp', 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'ig_comment' => 'Komentar IG', 'fb_comment' => 'Komentar FB'];

    public const COMMENT_CHANNELS = ['ig_comment', 'fb_comment'];

    public static function find(string $tenantId): ?object
    {
        return DB::table('whatsapp_settings')->where('tenant_id', $tenantId)->first();
    }

    public static function isReady(?object $setting): bool
    {
        return $setting !== null && $setting->is_active && $setting->phone_number_id && $setting->access_token && $setting->app_secret;
    }

    public static function client(object $setting): WhatsAppClient
    {
        return new WhatsAppClient((string) $setting->phone_number_id, Crypt::decryptString($setting->access_token));
    }

    /** Whether the shop is inside its configured opening hours at the given local time. */
    public static function isOpen(object $setting, Carbon $local): bool
    {
        $days = array_filter(array_map('intval', explode(',', (string) $setting->open_days)), fn (int $day) => $day >= 1 && $day <= 7);
        if (! in_array($local->dayOfWeekIso, $days, true)) {
            return false;
        }
        $time = $local->format('H:i');

        return $time >= $setting->open_time && $time < $setting->close_time;
    }

    /** Count of conversations that need attention: unread, or waiting longer than the SLA. */
    public static function attentionCounts(string $tenantId): array
    {
        $setting = self::find($tenantId);
        if (! $setting) {
            return ['unread' => 0, 'overdue' => 0];
        }
        $unread = (int) DB::table('inbox_conversations')->where('tenant_id', $tenantId)->where('status', 'open')->where('unread_count', '>', 0)->count();
        $overdue = (int) DB::table('inbox_conversations')->where('tenant_id', $tenantId)->where('status', 'open')
            ->whereNotNull('awaiting_reply_since')->where('awaiting_reply_since', '<=', now()->subMinutes((int) $setting->sla_minutes))->count();

        return ['unread' => $unread, 'overdue' => $overdue];
    }

    public static function meta(object $setting): MetaClient
    {
        return new MetaClient(Crypt::decryptString($setting->page_access_token));
    }

    public static function claude(object $setting): ClaudeClient
    {
        return new ClaudeClient(Crypt::decryptString($setting->ai_api_key));
    }

    public static function aiReady(?object $setting): bool
    {
        return $setting !== null && $setting->ai_enabled && $setting->ai_api_key;
    }

    /** Whether the credentials needed to reply on this channel are complete. */
    public static function channelReady(?object $setting, string $channel): bool
    {
        if ($setting === null) {
            return false;
        }
        if ($channel === 'whatsapp') {
            return self::isReady($setting);
        }
        $metaReady = $setting->meta_enabled && $setting->page_access_token && $setting->app_secret;

        return match ($channel) {
            'instagram', 'ig_comment' => $metaReady && $setting->ig_account_id,
            'facebook', 'fb_comment' => $metaReady && $setting->fb_page_id,
            default => false,
        };
    }

    /**
     * How a free-form reply may be sent right now: free, human_agent (Meta tag, up to 7 days),
     * template (WhatsApp only, outside 24 hours) or closed.
     */
    public static function sendMode(object $conversation, ?Carbon $now = null): string
    {
        if (in_array($conversation->channel, self::COMMENT_CHANNELS, true)) {
            return 'free';
        }
        $now ??= now();
        $inbound = $conversation->last_inbound_at ? Carbon::parse($conversation->last_inbound_at) : null;
        if ($inbound && $inbound->copy()->addHours(self::WINDOW_HOURS)->greaterThan($now)) {
            return 'free';
        }
        if ($conversation->channel === 'whatsapp') {
            return 'template';
        }

        return $inbound && $inbound->copy()->addDays(self::HUMAN_AGENT_DAYS)->greaterThan($now) ? 'human_agent' : 'closed';
    }
}
