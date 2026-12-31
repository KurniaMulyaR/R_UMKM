<?php

namespace App\Support;

use App\Services\ClaudeClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class AiSettings
{
    public const MODELS = ['claude-haiku-5-5' => 'Claude Haiku 5.5 (hemat, cepat)', 'claude-sonnet-5-5' => 'Claude Sonnet 5.5 (seimbang)', 'claude-opus-5-5' => 'Claude Opus 5.5 (paling teliti, paling mahal)'];

    public static function find(string $tenantId): ?object
    {
        return DB::table('ai_settings')->where('tenant_id', $tenantId)->first();
    }

    /** Kunci toko sendiri lebih dulu; kalau kosong, pakai kunci AI kotak masuk yang sudah aktif. */
    public static function apiKey(string $tenantId): ?string
    {
        $setting = self::find($tenantId);
        if ($setting !== null && $setting->api_key) {
            return Crypt::decryptString($setting->api_key);
        }
        $inbox = InboxSettings::find($tenantId);

        return InboxSettings::aiReady($inbox) ? Crypt::decryptString($inbox->ai_api_key) : null;
    }

    public static function isReady(string $tenantId): bool
    {
        $setting = self::find($tenantId);

        return $setting !== null && $setting->enabled && self::apiKey($tenantId) !== null;
    }

    public static function model(string $tenantId): string
    {
        $model = self::find($tenantId)->model ?? 'claude-sonnet-5-5';

        return array_key_exists($model, self::MODELS) ? $model : 'claude-sonnet-5-5';
    }

    public static function client(string $tenantId): ClaudeClient
    {
        return new ClaudeClient((string) self::apiKey($tenantId), self::model($tenantId));
    }

    /** Batas pertanyaan per bulan menurut paket. */
    public static function quota(object $tenant): int
    {
        $base = (int) (config('rkasir.ai_quota')[$tenant->plan] ?? config('rkasir.ai_quota')['free']);
        $extra = (int) DB::table('ai_quota_grants')->where('tenant_id', $tenant->id)->where('period', Carbon::now($tenant->timezone)->format('Y-m'))->sum('extra');

        return $base + $extra;
    }

    /** Pertanyaan berhasil bulan ini (zona waktu toko). Gagal dan ringkasan otomatis tidak dihitung; draf pengeluaran dari teks/foto dihitung. */
    public static function used(object $tenant): int
    {
        $start = Carbon::now($tenant->timezone)->startOfMonth()->utc();

        return (int) DB::table('ai_requests')->where('tenant_id', $tenant->id)->whereIn('feature', ['assistant', 'draft_text', 'draft_receipt', 'draft_purchase', 'seo_suggest', 'community_answer'])->where('status', 'ok')->where('created_at', '>=', $start)->count();
    }
}
