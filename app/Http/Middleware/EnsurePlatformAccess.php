<?php

namespace App\Http\Middleware;

use App\Support\PlatformRoles;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Membatasi halaman panel master menurut peran: Super Admin, Dukungan, Keuangan, Analis, Read-only. */
class EnsurePlatformAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $role = PlatformRoles::currentRole();
        $area = PlatformRoles::areaFor($request->route()?->getName());
        $write = ! $request->isMethodSafe();
        $allowed = $role === 'super_admin' || ($area !== null && PlatformRoles::allows($role, $area, $write));
        abort_unless($allowed, 403, 'Peran '.(PlatformRoles::ROLES[$role] ?? $role).' tidak punya akses ke halaman ini.');
        $request->attributes->set('platform_role', $role);
        view()->share('platformRole', $role);

        return $next($request);
    }
}
