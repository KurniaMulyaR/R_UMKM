<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Sends installment and rental reminders through approved WhatsApp templates and keeps the chat history in the inbox.
 */
class WhatsAppReminder
{
    /** Template texts the owner must submit to Meta (category Utility, language Indonesian). */
    public const TEMPLATE_TEXTS = [
        'pengingat_cicilan' => 'Assalamualaikum {{1}}, ini pengingat dari {{2}}. Angsuran ke-{{3}} akad {{4}} sebesar {{5}} {{6}}. Jika ada kendala pembayaran, silakan hubungi kami agar dibantu. Terima kasih.',
        'pengingat_servis_aset' => 'Halo {{1}}, ini pengingat dari {{2}}. Aset {{3}} ({{4}}) {{5}}. Mohon dijadwalkan servis atau pengecekannya. Terima kasih.',
        'pengingat_dokumen_aset' => 'Halo {{1}}, ini pengingat dari {{2}}. Untuk aset {{3}} ({{4}}), {{5}}. Mohon segera diurus. Terima kasih.',
        'pengingat_sewa' => 'Halo {{1}}, ini pengingat dari {{2}}. Sewa {{3}} nomor {{4}} {{5}}. Mohon dikembalikan tepat waktu atau hubungi kami untuk perpanjangan. Terima kasih.',
    ];

    /**
     * Sends a template to a phone number and records it in the inbox. Returns the WhatsApp message id.
     *
     * @param  array<int, string>  $params
     */
    public static function send(object $setting, string $tenantId, ?string $customerId, string $name, string $phone, string $template, array $params, ?string $userId): string
    {
        if (! InboxSettings::isReady($setting)) {
            throw new RuntimeException('WhatsApp resmi belum aktif di Pengaturan WhatsApp.');
        }
        $number = InboxPhone::international($phone);
        if (strlen($number) < 9) {
            throw new RuntimeException('Nomor telepon pelanggan belum valid.');
        }
        if ($customerId && DB::table('customers')->where('id', $customerId)->where('reminders_opt_out', true)->exists()) {
            throw new RuntimeException('Pelanggan memilih berhenti menerima pengingat WhatsApp.');
        }
        $externalId = InboxSettings::client($setting)->sendTemplate($number, $template, $setting->reminder_language ?: 'id', $params);
        self::record($tenantId, $customerId, $name, $number, '[Template '.$template.'] '.implode(' | ', $params), $externalId, $userId);

        return $externalId;
    }

    /** Mirrors the reminder into the customer's WhatsApp conversation so replies land in the same thread. */
    private static function record(string $tenantId, ?string $customerId, string $name, string $number, string $body, string $externalId, ?string $userId): void
    {
        $conversation = DB::table('inbox_conversations')->where('tenant_id', $tenantId)->where('channel', 'whatsapp')->where('contact_id', $number)->first();
        $preview = Str::limit('Anda: '.$body, 150, '…');
        if ($conversation) {
            DB::table('inbox_conversations')->where('id', $conversation->id)->update(['last_message_at' => now(), 'last_message_preview' => $preview, 'updated_at' => now()]);
            $conversationId = $conversation->id;
        } else {
            $conversationId = (string) Str::uuid();
            DB::table('inbox_conversations')->insert([
                'id' => $conversationId, 'tenant_id' => $tenantId, 'channel' => 'whatsapp', 'contact_id' => $number, 'contact_name' => $name, 'customer_id' => $customerId,
                'status' => 'resolved', 'last_message_at' => now(), 'last_message_preview' => $preview, 'unread_count' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('inbox_messages')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'conversation_id' => $conversationId, 'direction' => 'out', 'type' => 'template', 'body' => $body,
            'external_id' => $externalId, 'status' => 'sent', 'sent_by_user_id' => $userId, 'is_auto' => $userId === null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<int, string> */
    public static function installmentParams(object $tenant, object $customer, object $contract, object $schedule, Carbon $today): array
    {
        $remaining = max(0, round((float) $schedule->amount - (float) $schedule->paid_amount, 2));
        $due = Carbon::parse($schedule->due_date);
        $phrase = $due->isSameDay($today) ? 'jatuh tempo hari ini' : ($due->lt($today) ? 'sudah lewat jatuh tempo sejak '.$due->format('d/m/Y') : 'jatuh tempo pada '.$due->format('d/m/Y'));

        return [self::first($customer->name), $tenant->name, (string) $schedule->sequence, $contract->contract_number, 'Rp '.number_format($remaining, 0, ',', '.'), $phrase];
    }

    /** @return array<int, string> */
    public static function assetParams(object $tenant, object $employee, object $asset, Carbon $today): array
    {
        $due = Carbon::parse($asset->next_maintenance_due, $tenant->timezone)->startOfDay();
        $phrase = $due->isSameDay($today) ? 'jadwal perawatannya hari ini' : ($due->lt($today) ? 'sudah lewat jadwal perawatan sejak '.$due->format('d/m/Y') : 'jadwal perawatannya '.$due->format('d/m/Y'));

        return [self::first($employee->name), $tenant->name, Str::limit($asset->name, 80, '…'), $asset->code, $phrase];
    }

    /** @return array<int, string> */
    public static function assetDocumentParams(object $tenant, object $employee, object $asset, string $label, string $date, Carbon $today): array
    {
        $due = Carbon::parse($date, $tenant->timezone)->startOfDay();
        $phrase = $label.($due->isSameDay($today) ? ' jatuh tempo hari ini' : ($due->lt($today) ? ' sudah lewat sejak '.$due->format('d/m/Y') : ' jatuh tempo '.$due->format('d/m/Y')));

        return [self::first($employee->name), $tenant->name, Str::limit($asset->name, 80, '…'), $asset->code, $phrase];
    }

    /** UUID tetap dari aset dan tanggal jadwal, supaya tiap jadwal servis baru bisa diingatkan lagi. */
    public static function assetReference(string $assetId, string $dueDate): string
    {
        $hash = md5($assetId.'|'.$dueDate);

        return substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-'.substr($hash, 12, 4).'-'.substr($hash, 16, 4).'-'.substr($hash, 20, 12);
    }

    /** @return array<int, string> */
    public static function rentalParams(object $tenant, object $rental, string $itemsSummary, Carbon $now): array
    {
        $due = Carbon::parse($rental->due_at, $tenant->timezone);
        $phrase = $due->lt($now) ? 'sudah lewat batas pengembalian sejak '.$due->format('d/m/Y H:i')
            : ($due->isSameDay($now) ? 'jatuh tempo hari ini pukul '.$due->format('H:i') : 'dijadwalkan kembali '.$due->format('d/m/Y H:i'));

        return [self::first($rental->renter_name), $tenant->name, $itemsSummary, $rental->rental_number, $phrase];
    }

    public static function rentalItemsSummary(string $tenantId, string $rentalId): string
    {
        $lines = DB::table('rental_lines')->where('tenant_id', $tenantId)->where('rental_id', $rentalId)->get(['item_name'])->countBy('item_name');
        $text = $lines->map(fn (int $count, string $item) => $count > 1 ? $item.' ('.$count.' unit)' : $item)->implode(', ');

        return Str::limit($text !== '' ? $text : 'alat', 100, '…');
    }

    private static function first(string $name): string
    {
        return Str::limit(trim(explode(' ', trim($name))[0]) ?: 'Kak', 40, '');
    }
}
