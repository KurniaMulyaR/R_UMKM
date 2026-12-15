<?php

namespace App\Support;

use App\Services\WhatsAppClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class InboxSettings
{
    public const LABELS = ['tanya_harga' => 'Tanya harga', 'pesanan' => 'Pesanan', 'komplain' => 'Komplain', 'lainnya' => 'Lainnya'];

    /** Free-form replies are only allowed this many hours after the customer's last message. */
    public const WINDOW_HOURS = 24;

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

    public static function windowOpen(?string $lastInboundAt, ?Carbon $now = null): bool
    {
        if (! $lastInboundAt) {
            return false;
        }

        return Carbon::parse($lastInboundAt)->addHours(self::WINDOW_HOURS)->greaterThan($now ?? now());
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
}
