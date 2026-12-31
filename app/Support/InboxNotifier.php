<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class InboxNotifier
{
    /** Memberi tahu pemilik lewat WhatsApp (templat yang sama dengan pesan masuk) bahwa ada pesanan baru dari toko online. Gagal tidak boleh menggagalkan pesanan. */
    public static function webOrder(object $setting, string $number, string $customerName, int $total): void
    {
        if (! $setting->owner_notify_enabled || ! $setting->owner_notify_phone || ! $setting->owner_notify_template || ! InboxSettings::isReady($setting)) {
            return;
        }
        $summary = Str::limit('Pesanan '.$number.' dari '.trim(preg_replace('/\s+/', ' ', $customerName) ?? '').' Rp '.number_format($total, 0, ',', '.'), 100, '…');
        try {
            InboxSettings::client($setting)->sendTemplate(InboxPhone::international($setting->owner_notify_phone), $setting->owner_notify_template, $setting->owner_notify_language ?: 'id', [$summary]);
        } catch (Throwable $exception) {
            Log::warning('Notifikasi pesanan web ke pemilik gagal: '.$exception->getMessage());
        }
    }

    /** Kabar penting komunitas (balasan resmi tim) ke pemilik toko. Gagal tidak boleh menghentikan balasan. */
    public static function communityActivity(object $setting, string $summary): void
    {
        if (! $setting->owner_notify_enabled || ! $setting->owner_notify_phone || ! $setting->owner_notify_template || ! InboxSettings::isReady($setting)) {
            return;
        }
        try {
            InboxSettings::client($setting)->sendTemplate(InboxPhone::international($setting->owner_notify_phone), $setting->owner_notify_template, $setting->owner_notify_language ?: 'id', [Str::limit(trim(preg_replace('/\s+/', ' ', $summary) ?? ''), 100, '…')]);
        } catch (Throwable $exception) {
            Log::warning('Notifikasi komunitas gagal: '.$exception->getMessage());
        }
    }

    /** Pengingat acara komunitas ke pemilik lewat templat notifikasi yang sama. Gagal tidak boleh menghentikan pengingat lain. */
    public static function communityEvent(object $setting, string $title, string $when): void
    {
        if (! $setting->owner_notify_enabled || ! $setting->owner_notify_phone || ! $setting->owner_notify_template || ! InboxSettings::isReady($setting)) {
            return;
        }
        $summary = Str::limit('Pengingat acara komunitas: '.trim(preg_replace('/\s+/', ' ', $title) ?? '').', '.$when, 100, '…');
        try {
            InboxSettings::client($setting)->sendTemplate(InboxPhone::international($setting->owner_notify_phone), $setting->owner_notify_template, $setting->owner_notify_language ?: 'id', [$summary]);
        } catch (Throwable $exception) {
            Log::warning('Pengingat acara komunitas gagal: '.$exception->getMessage());
        }
    }

    /**
     * Tells the owner on WhatsApp that a customer wrote. Sent as an approved utility template (it is almost always
     * outside the 24-hour window), filtered by keywords and rate limited so the owner's phone is not flooded.
     */
    public static function inbound(object $setting, string $contactName, string $body, string $contactId): void
    {
        if (! $setting->owner_notify_enabled || ! $setting->owner_notify_phone || ! $setting->owner_notify_template || ! InboxSettings::isReady($setting)) {
            return;
        }
        $ownerNumber = InboxPhone::international($setting->owner_notify_phone);
        if ($contactId === $ownerNumber) {
            return;
        }
        $keywords = array_filter(array_map('trim', explode(',', mb_strtolower((string) $setting->owner_notify_keywords))));
        if ($keywords !== [] && ! collect($keywords)->contains(fn (string $keyword) => str_contains(mb_strtolower($body), $keyword))) {
            return;
        }
        if ($setting->last_owner_notify_at && now()->subMinutes((int) $setting->owner_notify_interval_minutes)->lessThan($setting->last_owner_notify_at)) {
            return;
        }
        $summary = Str::limit(trim(preg_replace('/\s+/', ' ', $contactName.': '.$body) ?? ''), 100, '…');
        try {
            InboxSettings::client($setting)->sendTemplate($ownerNumber, $setting->owner_notify_template, $setting->owner_notify_language ?: 'id', [$summary]);
        } catch (Throwable $exception) {
            Log::warning('Notifikasi WhatsApp ke pemilik gagal: '.$exception->getMessage());

            return;
        }
        DB::table('whatsapp_settings')->where('id', $setting->id)->update(['last_owner_notify_at' => now()]);
    }
}
