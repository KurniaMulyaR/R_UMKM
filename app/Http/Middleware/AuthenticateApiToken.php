<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\ApiTokens;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiToken
{
    public function handle(Request $request, Closure $next, string $scope = 'read'): Response
    {
        $raw = (string) $request->bearerToken();
        $token = $raw !== '' ? ApiTokens::find($raw) : null;
        if (! $token || ! ApiTokens::isUsable($token)) {
            return response()->json(['message' => 'Token API tidak valid, kedaluwarsa, atau sudah dicabut.'], 401);
        }

        $tenant = DB::table('tenants')->where('id', $token->tenant_id)->where('status', 'active')->first();
        $membership = DB::table('tenant_user')->where('tenant_id', $token->tenant_id)->where('user_id', $token->user_id)->where('status', 'active')->first();
        $outlet = DB::table('outlets')->where('tenant_id', $token->tenant_id)->where('id', $token->outlet_id)->where('status', 'active')->first();
        $user = User::find($token->user_id);
        if (! $tenant || ! $membership || ! $outlet || ! $user) {
            return response()->json(['message' => 'Token API tidak valid, kedaluwarsa, atau sudah dicabut.'], 401);
        }

        $key = 'api-token:'.$token->id;
        if (RateLimiter::tooManyAttempts($key, $token->rate_limit_per_minute)) {
            return response()->json(['message' => 'Terlalu banyak permintaan.'], 429, ['Retry-After' => RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);

        if ($scope === 'write' && $token->scope !== 'write') {
            return response()->json(['message' => 'Token ini hanya punya akses baca.'], 403);
        }

        DB::table('api_tokens')->where('id', $token->id)->update(['last_used_at' => now()]);
        Auth::setUser($user);
        $request->attributes->set('tenant', $tenant);
        $request->attributes->set('outlet', $outlet);
        $request->attributes->set('api_token', $token);

        return $next($request);
    }
}
