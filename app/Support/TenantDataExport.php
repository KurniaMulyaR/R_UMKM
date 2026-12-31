<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Ekspor seluruh data satu toko sebagai JSON dan penghapusan permanen setelah masa tunggu.
 * Kolom rahasia (kata sandi, token, kunci) tidak ikut diekspor.
 */
class TenantDataExport
{
    private const SECRET_COLUMN = '/(password|token|secret|api_key|_key$|two_factor|remember|credential)/i';

    /** @return list<string> */
    public static function tables(): array
    {
        $tables = [];
        foreach (Schema::getTables() as $table) {
            $name = (string) $table['name'];
            if ($name === 'tenants' || str_starts_with($name, 'platform_') || ! Schema::hasColumn($name, 'tenant_id')) {
                continue;
            }
            $tables[] = $name;
        }
        sort($tables);

        return $tables;
    }

    /** Menulis JSON langsung ke keluaran agar toko besar tidak memenuhi memori. */
    public static function stream(string $tenantId): void
    {
        $tenant = (array) DB::table('tenants')->where('id', $tenantId)->first();
        echo '{"exported_at":'.json_encode(now()->toIso8601String()).',"tenant":'.json_encode(self::mask($tenant), JSON_UNESCAPED_UNICODE).',"tables":{';
        $firstTable = true;
        foreach (self::tables() as $table) {
            echo ($firstTable ? '' : ',').json_encode($table).':[';
            $firstTable = false;
            $firstRow = true;
            foreach (DB::table($table)->where('tenant_id', $tenantId)->cursor() as $row) {
                echo ($firstRow ? '' : ',').json_encode(self::mask((array) $row), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                $firstRow = false;
            }
            echo ']';
        }
        echo '},"members":'.json_encode(DB::table('tenant_user')->join('users', 'users.id', '=', 'tenant_user.user_id')->where('tenant_user.tenant_id', $tenantId)->get(['users.name', 'users.email', 'users.phone', 'tenant_user.status'])->all(), JSON_UNESCAPED_UNICODE).'}';
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function mask(array $row): array
    {
        foreach ($row as $column => $value) {
            if (preg_match(self::SECRET_COLUMN, (string) $column) && $value !== null) {
                $row[$column] = '[disembunyikan]';
            }
        }

        return $row;
    }

    /** Hapus permanen: baris toko (anak tabel turun lewat kunci asing, sisa tanpa kunci asing disapu) dan folder berkas bernama ID toko di bawah tiap folder utama. */
    public static function purge(string $tenantId): void
    {
        foreach (Storage::disk('local')->directories() as $directory) {
            if (Storage::disk('local')->exists($directory.'/'.$tenantId)) {
                Storage::disk('local')->deleteDirectory($directory.'/'.$tenantId);
            }
        }
        DB::transaction(function () use ($tenantId): void {
            DB::table('tenants')->where('id', $tenantId)->delete();
            foreach (self::tables() as $table) {
                DB::table($table)->where('tenant_id', $tenantId)->delete();
            }
        });
    }
}
