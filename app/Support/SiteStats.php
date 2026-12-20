<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SiteStats
{
    public static function isBot(Request $request): bool
    {
        return $request->isMethod('HEAD') || (bool) preg_match('/bot|crawl|spider|slurp|preview|facebookexternalhit|whatsapp|headless/i', (string) $request->userAgent());
    }

    public static function source(Request $request): string
    {
        $utm = strtolower((string) $request->query('utm_source', ''));
        $medium = strtolower((string) $request->query('utm_medium', ''));
        if (in_array($medium, ['cpc', 'paid', 'ads'], true) || str_contains($utm, 'ads')) {
            return 'iklan';
        }
        $haystack = $utm !== '' ? $utm : strtolower((string) parse_url((string) $request->headers->get('referer'), PHP_URL_HOST));
        foreach (['google' => 'google', 'instagram' => 'instagram', 'facebook' => 'facebook', 'fb.' => 'facebook', 'whatsapp' => 'whatsapp', 'wa.me' => 'whatsapp', 'tiktok' => 'tiktok'] as $needle => $source) {
            if ($haystack !== '' && str_contains($haystack, $needle)) {
                return $source;
            }
        }

        return $haystack === '' ? 'langsung' : 'lainnya';
    }

    public static function record(object $tenant, Request $request, string $kind, ?string $productId = null): void
    {
        if (self::isBot($request)) {
            return;
        }
        $date = now($tenant->timezone)->toDateString();
        $source = self::source($request);
        $key = $productId ?? '';
        $updated = DB::table('site_stats_daily')->where(['tenant_id' => $tenant->id, 'stat_date' => $date, 'kind' => $kind, 'product_key' => $key, 'source' => $source])->increment('total');
        if (! $updated) {
            DB::table('site_stats_daily')->insertOrIgnore(['tenant_id' => $tenant->id, 'stat_date' => $date, 'kind' => $kind, 'product_key' => $key, 'source' => $source, 'total' => 1]);
        }
    }

    /** @return array{visits: int, wa_clicks: int, sources: array<string, int>, top_products: list<array{name: string, views: int}>} */
    public static function summary(object $tenant, int $days = 30): array
    {
        $from = now($tenant->timezone)->subDays($days)->toDateString();
        $rows = DB::table('site_stats_daily')->where('tenant_id', $tenant->id)->where('stat_date', '>=', $from)->get();
        $sources = $rows->where('kind', 'visit')->groupBy('source')->map(fn ($group) => (int) $group->sum('total'))->sortDesc()->all();
        $views = $rows->where('kind', 'product_view')->groupBy('product_key')->map(fn ($group) => (int) $group->sum('total'))->sortDesc()->take(5);
        $names = DB::table('products')->where('tenant_id', $tenant->id)->whereIn('id', $views->keys())->pluck('name', 'id');

        return [
            'visits' => (int) $rows->where('kind', 'visit')->sum('total'), 'wa_clicks' => (int) $rows->where('kind', 'wa_click')->sum('total'), 'sources' => $sources,
            'top_products' => $views->map(fn ($count, $id) => ['name' => (string) ($names[$id] ?? 'Produk'), 'views' => $count])->values()->all(),
        ];
    }
}
