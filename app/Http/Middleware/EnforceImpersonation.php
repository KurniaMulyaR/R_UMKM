<?php

namespace App\Http\Middleware;

use App\Support\SupportAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Selama "masuk sebagai toko": akhiri sesi bila habis/izin dicabut, blok pengaturan sensitif, dan catat tiap aksi tulis. */
class EnforceImpersonation
{
    /** Pola nama route yang tidak boleh diubah oleh tim dukungan. */
    private const BLOCKED = ['support-access.*', 'api-tokens.*', 'password.*', 'settings.update', 'staff.*', 'logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $sessionId = $request->hasSession() ? $request->session()->get('impersonation_id') : null;
        if (! $sessionId) {
            return $next($request);
        }
        $row = DB::table('impersonation_sessions')->where('id', $sessionId)->first();
        $grantOk = $row && DB::table('support_access_grants')->where('tenant_id', $row->tenant_id)->whereNull('revoked_at')->where('expires_at', '>', now())->exists();
        if (! $row || $row->ended_at || \Illuminate\Support\Carbon::parse($row->expires_at)->isPast() || ! $grantOk) {
            $tenantId = SupportAccess::end($request, ! $row || $row->ended_at ? 'sesi tidak berlaku' : (\Illuminate\Support\Carbon::parse($row->expires_at)->isPast() ? 'waktu habis' : 'izin dicabut'));

            return redirect($tenantId ? route('platform.tenants.show', $tenantId) : route('login'))->with('success', 'Sesi masuk sebagai toko telah berakhir.');
        }
        $name = (string) $request->route()?->getName();
        if (! $request->isMethodSafe()) {
            if ($name !== 'impersonate.stop' && $request->routeIs(...self::BLOCKED)) {
                abort(403, 'Pengaturan ini tidak dapat diubah saat masuk sebagai toko.');
            }
            SupportAccess::log($row->tenant_id, (string) $request->session()->get('impersonator_id'), 'support_access.action', $request->ip(), ['route' => $name, 'method' => $request->method()]);
        }
        view()->share('impersonation', $row);

        return $next($request);
    }
}
