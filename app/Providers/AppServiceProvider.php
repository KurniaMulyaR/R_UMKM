<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Http::globalMiddleware(fn (callable $handler) => function (\Psr\Http\Message\RequestInterface $request, array $options) use ($handler) {
            $provider = \App\Support\IntegrationLog::providerForHost($request->getUri()->getHost());
            if ($provider === null) {
                return $handler($request, $options);
            }
            $start = microtime(true);
            $tenantId = request()->attributes->get('tenant')->id ?? null;
            $path = $request->getUri()->getPath();

            return $handler($request, $options)->then(function ($response) use ($provider, $path, $start, $tenantId) {
                \App\Support\IntegrationLog::record($provider, 'out', $path, $response->getStatusCode(), null, (int) ((microtime(true) - $start) * 1000), $tenantId);

                return $response;
            }, function ($reason) use ($provider, $path, $start, $tenantId) {
                \App\Support\IntegrationLog::record($provider, 'out', $path, null, $reason instanceof \Throwable ? class_basename($reason).': '.$reason->getMessage() : 'gagal', (int) ((microtime(true) - $start) * 1000), $tenantId);

                return \GuzzleHttp\Promise\Create::rejectionFor($reason);
            });
        });

        RateLimiter::for('site-abuse-report', fn (Request $request) => Limit::perHour(5)
            ->by('site-abuse-report:'.($request->route('slug') ?? 'unknown').'|'.$request->ip()));

        RateLimiter::for('web-order', fn (Request $request) => Limit::perHour(10)
            ->by('web-order:'.($request->route('slug') ?? 'unknown').'|'.$request->ip()));
    }
}
