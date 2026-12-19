<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ApiTokens
{
    public const PREFIX = 'rk_';

    /**
     * Membuat token baru. Token mentah hanya dikembalikan di sini dan tidak pernah disimpan.
     *
     * @return array{id: string, token: string}
     */
    public static function create(string $tenantId, string $userId, string $outletId, string $name, string $scope, int $rateLimit, ?int $days): array
    {
        $token = self::PREFIX.Str::random(40);
        $id = (string) Str::uuid();
        DB::table('api_tokens')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'user_id' => $userId, 'outlet_id' => $outletId, 'name' => $name,
            'token_hash' => hash('sha256', $token), 'token_prefix' => substr($token, 0, 8), 'scope' => $scope,
            'rate_limit_per_minute' => $rateLimit, 'expires_at' => $days ? now()->addDays($days) : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['id' => $id, 'token' => $token];
    }

    public static function find(string $token): ?object
    {
        if (! str_starts_with($token, self::PREFIX) || strlen($token) !== 43) {
            return null;
        }

        return DB::table('api_tokens')->where('token_hash', hash('sha256', $token))->first();
    }

    public static function isUsable(object $token): bool
    {
        return ! $token->revoked_at && (! $token->expires_at || now()->lessThan($token->expires_at));
    }

    /** Kunci idempotensi bebas (bukan UUID) dipetakan deterministik ke UUID client_transaction_id per tenant. */
    public static function transactionId(string $tenantId, string $key): string
    {
        if (Str::isUuid($key)) {
            return strtolower($key);
        }
        $hex = md5($tenantId.'|'.$key);

        return sprintf('%s-%s-4%s-a%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 13, 3), substr($hex, 17, 3), substr($hex, 20, 12));
    }
}
