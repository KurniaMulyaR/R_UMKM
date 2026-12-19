<?php

namespace App\Support;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Tautan portal pelanggan: token acak, disimpan sebagai hash untuk pencarian dan salinan terenkripsi agar pemilik bisa menyalin ulang.
 */
class PortalLinks
{
    public const DEFAULT_DAYS = 30;

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * @return array{id: string, token: string}
     */
    public static function create(string $tenantId, string $saleId, ?string $userId, int $days = self::DEFAULT_DAYS): array
    {
        $token = Str::random(48);
        $id = (string) Str::uuid();
        DB::table('customer_portal_links')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'sale_id' => $saleId, 'token_hash' => self::hash($token),
            'token_encrypted' => Crypt::encryptString($token), 'created_by_user_id' => $userId,
            'expires_at' => now()->addDays($days), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['id' => $id, 'token' => $token];
    }

    /** Tautan aktif (belum dicabut dan belum kedaluwarsa) berdasarkan token mentah, atau null. */
    public static function findActive(string $token): ?object
    {
        if (strlen($token) !== 48) {
            return null;
        }
        $link = DB::table('customer_portal_links')->where('token_hash', self::hash($token))->first();
        if (! $link || $link->revoked_at || now()->greaterThan($link->expires_at)) {
            return null;
        }

        return $link;
    }

    public static function url(object $link): string
    {
        return route('portal.show', Crypt::decryptString($link->token_encrypted));
    }

    public static function balanceDue(object $sale): float
    {
        return max(0.0, round((float) $sale->grand_total - (float) $sale->returned_total - (float) $sale->paid_total, 2));
    }
}
