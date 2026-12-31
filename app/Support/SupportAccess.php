<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Masuk sebagai toko" untuk tim dukungan: butuh izin aktif dari pemilik toko, tiket terbuka milik toko itu, dan alasan.
 * Sesi dibatasi waktu (maksimal 60 menit dan tidak melewati izin), tercatat di log toko dan rantai audit panel.
 */
class SupportAccess
{
    public const MAX_MINUTES = 60;

    public static function activeGrant(string $tenantId): ?object
    {
        return DB::table('support_access_grants')->where('tenant_id', $tenantId)->whereNull('revoked_at')->where('expires_at', '>', now())->orderByDesc('expires_at')->first();
    }

    /** @return string|null pesan galat, null bila berhasil */
    public static function start(Request $request, string $tenantId, string $ticketId, string $reason): ?string
    {
        $tenant = DB::table('tenants')->where('id', $tenantId)->whereNull('deleted_at')->first();
        if (! $tenant || $tenant->status !== 'active') {
            return 'Toko tidak aktif.';
        }
        $grant = self::activeGrant($tenantId);
        if (! $grant) {
            return 'Pemilik toko belum memberi izin akses dukungan, atau izinnya sudah habis.';
        }
        if (! DB::table('support_tickets')->where('id', $ticketId)->where('tenant_id', $tenantId)->whereNotIn('status', ['closed', 'resolved'])->exists()) {
            return 'Pilih tiket terbuka milik toko ini.';
        }
        $target = $tenant->created_by_user_id ? DB::table('users')->where('id', $tenant->created_by_user_id)->where('status', 'active')->first(['id', 'is_platform_admin']) : null;
        if (! $target || $target->is_platform_admin || ! DB::table('tenant_user')->where('tenant_id', $tenantId)->where('user_id', $target->id)->where('status', 'active')->exists()) {
            return 'Akun pemilik toko tidak dapat dipakai untuk masuk.';
        }
        $adminId = (string) Auth::id();
        $expires = now()->addMinutes(self::MAX_MINUTES);
        if (\Illuminate\Support\Carbon::parse($grant->expires_at)->lessThan($expires)) {
            $expires = \Illuminate\Support\Carbon::parse($grant->expires_at);
        }
        $id = (string) Str::uuid();
        DB::table('impersonation_sessions')->insert(['id' => $id, 'tenant_id' => $tenantId, 'admin_user_id' => $adminId, 'target_user_id' => $target->id, 'ticket_id' => $ticketId, 'reason' => $reason,
            'started_at' => now(), 'expires_at' => $expires, 'ip_address' => $request->ip(), 'created_at' => now(), 'updated_at' => now()]);
        self::log($tenantId, $adminId, 'support_access.started', $request->ip(), ['ticket' => $ticketId, 'reason' => $reason, 'until' => $expires->toDateTimeString()]);
        PlatformAudit::record('platform.impersonation_started', $tenantId, ['session' => $id, 'ticket' => $ticketId, 'reason' => $reason]);
        Auth::loginUsingId($target->id);
        $request->session()->regenerate();
        $request->session()->put(['impersonation_id' => $id, 'impersonator_id' => $adminId, 'active_tenant_id' => $tenantId]);
        $request->session()->forget('active_outlet_id');

        return null;
    }

    /** Akhiri sesi dan kembalikan akun tim dukungan. Aman dipanggil berulang. */
    public static function end(Request $request, string $reason = 'selesai'): ?string
    {
        $sessionId = $request->session()->get('impersonation_id');
        $adminId = $request->session()->get('impersonator_id');
        if (! $sessionId || ! $adminId) {
            return null;
        }
        $row = DB::table('impersonation_sessions')->where('id', $sessionId)->first();
        if ($row && ! $row->ended_at) {
            DB::table('impersonation_sessions')->where('id', $sessionId)->update(['ended_at' => now(), 'updated_at' => now()]);
            self::log($row->tenant_id, (string) $adminId, 'support_access.ended', $request->ip(), ['reason' => $reason]);
            PlatformAudit::record('platform.impersonation_ended', $row->tenant_id, ['session' => $sessionId, 'reason' => $reason]);
        }
        $request->session()->forget(['impersonation_id', 'impersonator_id', 'active_tenant_id', 'active_outlet_id']);
        Auth::loginUsingId($adminId);
        $request->session()->regenerate();

        return $row->tenant_id ?? null;
    }

    /** @param array<string, mixed> $after */
    public static function log(string $tenantId, string $actorId, string $action, ?string $ip, array $after): void
    {
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'actor_user_id' => $actorId, 'action' => $action, 'subject_type' => 'tenant', 'subject_id' => $tenantId,
            'before' => json_encode([]), 'after' => json_encode($after), 'ip_address' => $ip, 'occurred_at' => now()]);
    }
}
