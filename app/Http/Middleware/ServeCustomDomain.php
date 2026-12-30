<?php

namespace App\Http\Middleware;

use App\Http\Controllers\PublicCatalogController;
use App\Support\CustomDomains;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Melayani halaman toko publik di domain sendiri atau subdomain gratis. Host aplikasi utama tidak tersentuh.
 */
class ServeCustomDomain
{
    public function handle(Request $request, Closure $next): Response
    {
        $host = strtolower($request->getHost());
        if (CustomDomains::isOwnHost($host) && ! str_ends_with($host, '.'.(string) config('rkasir.site_base_domain'))) {
            return $next($request);
        }
        $tenant = CustomDomains::tenantForHost($host);
        if (! $tenant) {
            return $next($request);
        }
        if (RateLimiter::tooManyAttempts('site:'.$request->ip(), 120)) {
            abort(429);
        }
        RateLimiter::hit('site:'.$request->ip(), 60);
        $request->attributes->set('site_root', true);
        $controller = app(PublicCatalogController::class);
        $path = '/'.trim($request->path(), '/');
        $method = $request->getMethod();

        $result = match (true) {
            $method === 'GET' && $path === '/' => $controller->show($request, $tenant->slug),
            $method === 'GET' && $path === '/sitemap.xml' => $controller->sitemap($request, $tenant->slug),
            $method === 'GET' && $path === '/robots.txt' => $controller->robots($request, $tenant->slug),
            $method === 'POST' && $path === '/klik' => $controller->click($request, $tenant->slug),
            $method === 'GET' && (bool) preg_match('#^/foto/([0-9a-f-]{36})$#', $path, $m) => $controller->productPhoto($tenant->slug, $m[1]),
            $method === 'GET' && $path === '/blog' => $controller->blog($request, $tenant->slug),
            $method === 'GET' && (bool) preg_match('#^/halaman/([a-z0-9-]{3,80})$#', $path, $m) => $controller->staticPage($request, $tenant->slug, $m[1]),
            $method === 'GET' && (bool) preg_match('#^/pesanan/([a-z0-9]{40})$#', $path, $m) => $controller->orderPage($request, $tenant->slug, $m[1]),
            $method === 'POST' && (bool) preg_match('#^/pesanan/([a-z0-9]{40})/qris$#', $path, $m) => $controller->orderQris($request, $tenant->slug, $m[1]),
            $method === 'GET' && (bool) preg_match('#^/pesanan/([a-z0-9]{40})/qris/([0-9a-f-]{36})$#', $path, $m) => $controller->orderQrisStatus($request, $tenant->slug, $m[1], $m[2]),
            $method === 'POST' && $path === '/pesan' => $controller->order($request, $tenant->slug),
            $method === 'POST' && $path === '/lapor' => $controller->report($request, $tenant->slug),
            $method === 'GET' && (bool) preg_match('#^/produk/([0-9a-f-]{36})$#', $path, $m) => $controller->product($request, $tenant->slug, $m[1]),
            $method === 'GET' && (bool) preg_match('#^/aset/(logo|cover|galeri-[1-8])$#', $path, $m) => $controller->asset($tenant->slug, $m[1]),
            default => abort(404),
        };

        return $result instanceof Response ? $result : response($result->render());
    }
}
