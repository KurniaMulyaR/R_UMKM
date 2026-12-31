<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Log audit panel master berantai hash: tiap baris memuat hash baris sebelumnya, jadi baris yang diubah atau dihapus ketahuan lewat verify().
 * Aplikasi hanya menambah baris; perlindungan di tingkat database (hak akses tanpa UPDATE/DELETE) perlu diatur di server.
 */
class PlatformAudit
{
    public static function record(string $action, ?string $tenantId, array $detail = []): void
    {
        DB::transaction(function () use ($action, $tenantId, $detail): void {
            $prev = (string) (DB::table('platform_audit_chain')->orderByDesc('id')->lockForUpdate()->value('hash') ?? str_repeat('0', 64));
            $now = now();
            $json = $detail === [] ? null : json_encode($detail, JSON_UNESCAPED_UNICODE);
            $actor = auth()->id();
            DB::table('platform_audit_chain')->insert(['tenant_id' => $tenantId, 'actor_user_id' => $actor, 'action' => $action, 'detail' => $json, 'prev_hash' => $prev,
                'hash' => self::hash($prev, $tenantId, $actor, $action, $json, $now->format('Y-m-d H:i:s')), 'occurred_at' => $now]);
        });
    }

    /** @return array{ok: bool, rows: int, broken_at: ?int} */
    public static function verify(): array
    {
        $prev = str_repeat('0', 64);
        $rows = 0;
        foreach (DB::table('platform_audit_chain')->orderBy('id')->cursor() as $row) {
            $rows++;
            $expected = self::hash($prev, $row->tenant_id, $row->actor_user_id, $row->action, $row->detail, \Illuminate\Support\Carbon::parse($row->occurred_at)->format('Y-m-d H:i:s'));
            if ($row->prev_hash !== $prev || $row->hash !== $expected) {
                return ['ok' => false, 'rows' => $rows, 'broken_at' => (int) $row->id];
            }
            $prev = $row->hash;
        }

        return ['ok' => true, 'rows' => $rows, 'broken_at' => null];
    }

    private static function hash(string $prev, ?string $tenantId, ?string $actor, string $action, ?string $detail, string $at): string
    {
        return hash('sha256', implode('|', [$prev, (string) $tenantId, (string) $actor, $action, (string) $detail, $at, (string) config('app.key')]));
    }
}
