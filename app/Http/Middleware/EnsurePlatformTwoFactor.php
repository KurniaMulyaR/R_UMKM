<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** 2FA wajib untuk semua pengguna panel master (dapat dimatikan lewat PLATFORM_REQUIRE_2FA=false hanya untuk pengembangan). */
class EnsurePlatformTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('rkasir.platform_require_2fa')) {
            return $next($request);
        }
        $confirmed = DB::table('users')->where('id', $request->user()->id)->whereNotNull('two_factor_confirmed_at')->exists();
        if (! $confirmed) {
            return redirect()->route('platform.2fa.setup')->withErrors(['code' => 'Aktifkan 2FA dulu untuk membuka panel master.']);
        }
        if (! $request->session()->get('platform_2fa_ok')) {
            return redirect()->route('platform.2fa.challenge');
        }

        return $next($request);
    }
}
