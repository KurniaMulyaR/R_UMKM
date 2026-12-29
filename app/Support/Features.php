<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Fitur yang bisa dimatikan per toko oleh pengelola platform (feature flag). Bawaan: semua aktif. */
class Features
{
    /** @var array<string, array{label: string, routes: list<string>}> */
    public const KEYS = [
        'marketplace' => ['label' => 'Marketplace', 'routes' => ['marketplace.']],
        'ads' => ['label' => 'Iklan Meta', 'routes' => ['ads.']],
        'social' => ['label' => 'Media sosial', 'routes' => ['social.']],
        'site' => ['label' => 'Landing page, SEO & domain', 'routes' => ['site.', 'weborders.']],
        'community' => ['label' => 'Komunitas', 'routes' => ['community.']],
        'spotlight' => ['label' => 'Sorotan UMKM', 'routes' => ['spotlight.index', 'spotlight.consent', 'spotlight.withdraw', 'spotlight.respond', 'spotlight.objection']],
        'inbox' => ['label' => 'Kotak masuk WhatsApp', 'routes' => ['inbox.']],
        'rental' => ['label' => 'Sewa alat', 'routes' => ['rentals.']],
        'installment' => ['label' => 'Cicilan syariah', 'routes' => ['installments.']],
        'dinein' => ['label' => 'Dine-in dan dapur', 'routes' => ['dinein.']],
        'ai' => ['label' => 'Asisten AI', 'routes' => ['ai.', 'expenses.draft', 'purchasing.scan', 'site.services.suggest']],
        'api' => ['label' => 'REST API dan portal pelanggan', 'routes' => ['api-tokens.']],
    ];

    public static function keyForRoute(?string $routeName): ?string
    {
        foreach (self::KEYS as $key => $spec) {
            foreach ($spec['routes'] as $prefix) {
                if ($routeName !== null && str_starts_with($routeName, $prefix)) {
                    return $key;
                }
            }
        }

        return null;
    }

    public static function enabled(string $tenantId, string $key): bool
    {
        return ! DB::table('tenant_feature_flags')->where('tenant_id', $tenantId)->where('feature', $key)->where('enabled', false)->exists();
    }

    /** @return list<string> kunci fitur yang dimatikan */
    public static function disabledFor(string $tenantId): array
    {
        return DB::table('tenant_feature_flags')->where('tenant_id', $tenantId)->where('enabled', false)->pluck('feature')->all();
    }
}
