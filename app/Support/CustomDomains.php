<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CustomDomains
{
    public const VERIFY_PREFIX = '_rkasir-verify.';

    public static function normalize(string $input): string
    {
        $host = strtolower(trim($input));
        $host = preg_replace('#^https?://#', '', $host) ?? $host;

        return rtrim(explode('/', $host)[0], '.');
    }

    public static function isValid(string $host): bool
    {
        return strlen($host) <= 190 && (bool) preg_match('/^(?=.{4,190}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $host);
    }

    public static function allowedForPlan(object $tenant): bool
    {
        return in_array($tenant->plan, config('rkasir.pro_plans'), true);
    }

    /** Domain bawaan aplikasi yang tidak boleh dipakai sebagai domain toko. */
    public static function isOwnHost(string $host): bool
    {
        $app = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $base = strtolower((string) config('rkasir.site_base_domain'));

        return $host === $app || $host === 'localhost' || ($base !== '' && ($host === $base || str_ends_with($host, '.'.$base)));
    }

    public static function create(string $tenantId, string $domain): string
    {
        $id = (string) Str::uuid();
        DB::table('custom_domains')->insert(['id' => $id, 'tenant_id' => $tenantId, 'domain' => $domain, 'verify_token' => Str::lower(Str::random(32)), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /**
     * Memeriksa DNS: kepemilikan lewat TXT, lalu arah domain lewat CNAME atau A record.
     */
    public static function check(object $domain, DnsLookup $dns): string
    {
        $message = '';
        $status = 'pending';
        $verified = $domain->verified_at !== null;
        if (! $verified) {
            $verified = in_array($domain->verify_token, array_map('trim', $dns->txt(self::VERIFY_PREFIX.$domain->domain)), true);
        }
        if (! $verified) {
            $message = 'Catatan TXT '.self::VERIFY_PREFIX.$domain->domain.' belum ditemukan atau nilainya belum sama.';
        } else {
            $status = 'verified';
            $target = strtolower(rtrim((string) config('rkasir.domain_target'), '.'));
            $ips = (array) config('rkasir.domain_target_ips');
            $pointsOk = ($target !== '' && in_array($target, $dns->cname($domain->domain), true)) || ($ips !== [] && array_intersect($ips, $dns->a($domain->domain)) !== []);
            if ($pointsOk) {
                $status = 'active';
                $message = 'Domain aktif.';
            } else {
                $message = 'Kepemilikan terverifikasi, tetapi domain belum diarahkan ke R Kasir (CNAME atau A record).';
            }
        }
        DB::table('custom_domains')->where('id', $domain->id)->update([
            'status' => $status, 'verified_at' => $verified ? ($domain->verified_at ?? now()) : null, 'last_checked_at' => now(), 'last_check_message' => $message, 'updated_at' => now(),
        ]);

        return $status;
    }

    public static function activeFor(object $tenant): ?object
    {
        if (! self::allowedForPlan($tenant)) {
            return null;
        }

        return DB::table('custom_domains')->where('tenant_id', $tenant->id)->where('status', 'active')->first();
    }

    /** Alamat dasar situs publik toko: domain sendiri bila aktif, jika tidak alamat /toko/{slug}. */
    public static function baseUrl(object $tenant): string
    {
        $domain = self::activeFor($tenant);

        return $domain ? 'https://'.$domain->domain : url('/toko/'.$tenant->slug);
    }

    /** Mencari toko dari host permintaan: domain sendiri aktif (paket Pro) atau subdomain gratis. */
    public static function tenantForHost(string $host): ?object
    {
        if (self::isOwnHost($host) && ! str_ends_with($host, '.'.(string) config('rkasir.site_base_domain'))) {
            return null;
        }
        $base = (string) config('rkasir.site_base_domain');
        if ($base !== '' && str_ends_with($host, '.'.$base)) {
            $slug = substr($host, 0, -strlen('.'.$base));

            return DB::table('tenants')->where('slug', $slug)->where('status', 'active')->whereNull('deleted_at')->first();
        }
        $domain = DB::table('custom_domains')->where('domain', $host)->where('status', 'active')->first();
        if (! $domain) {
            return null;
        }
        $tenant = DB::table('tenants')->where('id', $domain->tenant_id)->where('status', 'active')->whereNull('deleted_at')->first();

        return $tenant && self::allowedForPlan($tenant) ? $tenant : null;
    }
}
