<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Catatan panggilan integrasi: hanya metadata (penyedia, jalur tanpa query, status, durasi, galat singkat), tanpa isi permintaan, header, atau token. */
class IntegrationLog
{
    /** @var array<string, string> */
    public const OUTBOUND_HOSTS = ['api.anthropic.com' => 'claude', 'api.xendit.co' => 'xendit', 'graph.facebook.com' => 'meta'];

    public const PROVIDERS = ['claude' => 'Claude AI', 'xendit' => 'Xendit', 'whatsapp' => 'WhatsApp', 'meta' => 'Meta'];

    public static function record(string $provider, string $direction, string $endpoint, ?int $status, ?string $error, int $durationMs, ?string $tenantId = null): void
    {
        try {
            DB::table('integration_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'provider' => $provider, 'direction' => $direction, 'endpoint' => Str::limit(self::cleanPath($endpoint), 120, ''),
                'status_code' => $status, 'ok' => $error === null && ($status === null || $status < 400), 'duration_ms' => $durationMs, 'error' => $error ? Str::limit($error, 200, '') : null, 'created_at' => now()]);
        } catch (Throwable) {
            // Pencatatan tidak boleh mengganggu panggilan aslinya.
        }
    }

    /** Buang query string dan ganti potongan jalur yang mirip ID/token agar tidak tersimpan. */
    public static function cleanPath(string $path): string
    {
        $path = explode('?', $path)[0];

        return (string) preg_replace('#/[0-9a-fA-F-]{20,}|/[A-Za-z0-9_-]{32,}#', '/{id}', $path);
    }

    public static function providerForHost(string $host): ?string
    {
        return self::OUTBOUND_HOSTS[strtolower($host)] ?? null;
    }
}
