<?php

namespace App\Support;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Permintaan layanan berbayar SEO dan domain. Layanan dikerjakan tim, bukan jaminan peringkat. */
class SiteServices
{
    public const TYPES = [
        'domain_purchase' => 'Beli domain lewat R Kasir',
        'seo_setup' => 'Setup SEO awal (Google Business Profile dan Search Console)',
        'seo_content' => 'Penulisan konten produk',
        'seo_monthly_report' => 'Laporan SEO bulanan',
        'email_addon' => 'Email bisnis (nama@domain-anda)',
    ];

    public const STATUSES = ['new' => 'Baru', 'in_progress' => 'Diproses', 'done' => 'Selesai', 'cancelled' => 'Dibatalkan'];

    /**
     * Identitas pemilik hanya dikirim ke registrar; disimpan terenkripsi dan dihapus saat permintaan selesai atau dibatalkan.
     *
     * @param  array{name: string, id_number: string, address: string, phone: string}  $identity
     */
    public static function create(string $tenantId, ?string $userId, string $type, array $payload, ?array $identity = null): string
    {
        $id = (string) Str::uuid();
        DB::table('site_service_requests')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'requested_by_user_id' => $userId, 'type' => $type, 'status' => 'new',
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'identity_encrypted' => $identity === null ? null : Crypt::encryptString(json_encode($identity, JSON_UNESCAPED_UNICODE)),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** @return array<string, string>|null */
    public static function identity(object $request): ?array
    {
        if ($request->identity_encrypted === null) {
            return null;
        }
        try {
            return (array) json_decode(Crypt::decryptString($request->identity_encrypted), true);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function idNumberValid(string $number): bool
    {
        return preg_match('/^\d{15,16}$/', preg_replace('/[\s.\-]/', '', $number) ?? '') === 1;
    }

    /** Petunjuk kasar dari DNS; ketersediaan pasti dicek tim saat mendaftar ke registrar. */
    public static function availabilityHint(string $domain, DnsLookup $dns): string
    {
        return $dns->a($domain) === [] ? 'Belum ada alamat aktif di DNS, kemungkinan tersedia (dipastikan tim).' : 'Domain sudah dipakai, pilih nama lain.';
    }

    /** Domain yang kedaluwarsa dalam $days hari atau sudah lewat. */
    public static function expiringDomains(string $tenantId, int $days = 30): \Illuminate\Support\Collection
    {
        return DB::table('custom_domains')->where('tenant_id', $tenantId)->whereNotNull('expires_on')
            ->where('expires_on', '<=', now()->addDays($days)->toDateString())->orderBy('expires_on')->get();
    }
}
