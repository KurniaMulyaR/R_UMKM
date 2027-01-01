<?php

namespace App\Http\Middleware;

use App\Support\IntegrationLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Mencatat tiap webhook masuk (penyedia dari jalur /webhooks/{provider}/...) beserta status balasan dan durasinya. */
class LogWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        $start = microtime(true);
        $response = null;
        $error = null;
        try {
            $response = $next($request);
        } catch (\Throwable $exception) {
            $error = class_basename($exception).': '.$exception->getMessage();
            throw $exception;
        } finally {
            $provider = (string) $request->segment(2);
            if (isset(IntegrationLog::PROVIDERS[$provider])) {
                $status = $response?->getStatusCode();
                IntegrationLog::record($provider, 'in', '/webhooks/'.$provider.' '.$request->method(), $status ?? 500, $error ?? ($status !== null && $status >= 400 ? 'HTTP '.$status : null), (int) ((microtime(true) - $start) * 1000), (string) $request->route('tenantId') ?: null);
            }
        }

        return $response;
    }
}
