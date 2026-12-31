<?php

use App\Http\Middleware\EnsureActiveTenant;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureRole;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', api: __DIR__.'/../routes/api.php', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['tenant' => EnsureActiveTenant::class, 'role' => EnsureRole::class, 'platform' => EnsurePlatformAdmin::class, 'api.token' => \App\Http\Middleware\AuthenticateApiToken::class, 'platform.access' => \App\Http\Middleware\EnsurePlatformAccess::class, 'platform.2fa' => \App\Http\Middleware\EnsurePlatformTwoFactor::class]);
        $middleware->prepend(\App\Http\Middleware\ServeCustomDomain::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\EnforceImpersonation::class);
        $middleware->validateCsrfTokens(except: ['webhooks/*', 'toko/*/klik', 'toko/*/pesan']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
    })->create();
