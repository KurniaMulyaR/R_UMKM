<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Angka agregat untuk panel master: pertumbuhan, penggunaan modul, pendapatan langganan, dan skor kesehatan toko.
 * Hanya jumlah dan metadata; tidak membaca isi transaksi atau data pelanggan toko.
 */
class PlatformAnalytics
{
    private const MODULES = [
        'Kasir' => 'sales', 'Stok opname' => 'stock_counts', 'Pembelian (PO)' => 'purchase_orders', 'Dokumen (faktur)' => 'invoices', 'Sewa alat' => 'rentals', 'Cicilan' => 'installment_contracts',
        'Payroll' => 'payroll_runs', 'Dine-in' => 'dine_orders', 'Media sosial' => 'social_posts', 'Kotak masuk' => 'inbox_messages', 'Marketplace' => 'channel_orders', 'Iklan Meta' => 'ad_campaigns',
        'Absensi' => 'attendance_records', 'Komunitas' => 'community_posts',
    ];

    /** @return array<string, mixed> */
    public static function overview(): array
    {
        $now = now();
        $tenants = DB::table('tenants')->whereNull('deleted_at')->get(['id', 'created_at', 'business_type', 'plan', 'status', 'plan_expires_at']);
        $firstSale = DB::table('sales')->where('status', 'completed')->groupBy('tenant_id')->selectRaw('tenant_id, min(sold_at) as first_sale')->pluck('first_sale', 'tenant_id');
        $activeIn = fn (Carbon $from, Carbon $to) => DB::table('sales')->where('status', 'completed')->whereBetween('sold_at', [$from, $to])->distinct()->pluck('tenant_id')->all();

        $dau = count($activeIn($now->copy()->subDay(), $now));
        $wau = count($activeIn($now->copy()->subDays(7), $now));
        $recent = $activeIn($now->copy()->subDays(30), $now);
        $before = $activeIn($now->copy()->subDays(60), $now->copy()->subDays(30));
        $churned = array_diff($before, $recent);

        $window = $tenants->filter(fn ($t) => Carbon::parse($t->created_at)->between($now->copy()->subDays(90), $now->copy()->subDays(7)));
        $activated = $window->filter(fn ($t) => isset($firstSale[$t->id]) && Carbon::parse($firstSale[$t->id])->lte(Carbon::parse($t->created_at)->addDays(7)))->count();

        return [
            'tenants_total' => $tenants->count(), 'new_30d' => $tenants->filter(fn ($t) => Carbon::parse($t->created_at)->gte($now->copy()->subDays(30)))->count(),
            'dau' => $dau, 'wau' => $wau, 'mau' => count($recent),
            'activation_rate' => $window->count() > 0 ? round($activated / $window->count() * 100, 1) : null, 'activation_base' => $window->count(),
            'churn_rate' => count($before) > 0 ? round(count($churned) / count($before) * 100, 1) : null, 'churn_base' => count($before),
            'cohorts' => self::cohorts($tenants),
            'usage' => self::usage($now->copy()->subDays(30)),
            'by_niche' => $tenants->groupBy(fn ($t) => SiteBuilder::templateKeyFor($t->business_type))->map->count()->sortDesc()->all(),
            'by_plan' => $tenants->groupBy('plan')->map->count()->all(),
            'revenue' => self::revenue($tenants),
            'sales_by_source' => DB::table('sales')->where('status', 'completed')->where('sold_at', '>=', $now->copy()->subDays(30))->groupBy('source')->selectRaw('source, count(*) as total')->pluck('total', 'source')->all(),
            'ops' => self::operations(),
        ];
    }

    /**
     * Retensi per kohort bulan daftar: persen toko yang masih bertransaksi di bulan ke-0..3.
     *
     * @return list<array{month: string, size: int, retention: list<?float>}>
     */
    private static function cohorts($tenants): array
    {
        $from = now()->subMonths(8)->startOfMonth();
        $perMonth = DB::table('sales')->where('status', 'completed')->where('sold_at', '>=', $from)->selectRaw('tenant_id, substr(sold_at, 1, 7) as ym')->groupBy('tenant_id', 'ym')->get()->groupBy('ym')
            ->map(fn ($rows) => $rows->pluck('tenant_id')->all());
        $rows = [];
        for ($i = 5; $i >= 0; $i--) {
            $month = now()->subMonths($i)->startOfMonth();
            $cohort = $tenants->filter(fn ($t) => Carbon::parse($t->created_at)->format('Y-m') === $month->format('Y-m'))->pluck('id')->all();
            $retention = [];
            foreach ([0, 1, 2, 3] as $k) {
                $target = $month->copy()->addMonths($k);
                $retention[] = ($target->gt(now()) || $cohort === []) ? null : round(count(array_intersect($cohort, $perMonth[$target->format('Y-m')] ?? [])) / count($cohort) * 100, 1);
            }
            $rows[] = ['month' => $month->format('Y-m'), 'size' => count($cohort), 'retention' => $retention];
        }

        return $rows;
    }

    /** @return array<string, array{rows: int, tenants: int}> */
    private static function usage(Carbon $since): array
    {
        $usage = [];
        foreach (self::MODULES as $label => $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'created_at') || ! Schema::hasColumn($table, 'tenant_id')) {
                continue;
            }
            $usage[$label] = ['rows' => DB::table($table)->where('created_at', '>=', $since)->count(), 'tenants' => DB::table($table)->where('created_at', '>=', $since)->distinct()->count('tenant_id')];
        }
        uasort($usage, fn ($a, $b) => $b['tenants'] <=> $a['tenants']);

        return $usage;
    }

    /** @return array{mrr: int, paying: int, overdue: int, upgrades: int, downgrades: int, priced: bool} */
    private static function revenue($tenants): array
    {
        $prices = (array) config('rkasir.plan_prices');
        $order = array_flip(array_keys(\App\Http\Controllers\PlatformController::PLANS));
        $mrr = 0;
        $paying = 0;
        $overdue = 0;
        foreach ($tenants->where('status', 'active') as $tenant) {
            if (($prices[$tenant->plan] ?? 0) > 0) {
                $paying++;
                $mrr += (int) $prices[$tenant->plan];
            }
            if ($tenant->plan !== 'free' && $tenant->plan_expires_at !== null && Carbon::parse($tenant->plan_expires_at)->lt(now())) {
                $overdue++;
            }
        }
        $up = 0;
        $down = 0;
        foreach (DB::table('audit_logs')->where('action', 'platform.plan_changed')->where('occurred_at', '>=', now()->subDays(30))->get(['before', 'after']) as $log) {
            $from = $order[json_decode((string) $log->before, true)['plan'] ?? 'free'] ?? 0;
            $to = $order[json_decode((string) $log->after, true)['plan'] ?? 'free'] ?? 0;
            $to > $from ? $up++ : ($to < $from ? $down++ : null);
        }

        return ['mrr' => $mrr, 'paying' => $paying, 'overdue' => $overdue, 'upgrades' => $up, 'downgrades' => $down, 'priced' => array_sum($prices) > 0];
    }

    /** @return array<string, int> */
    private static function operations(): array
    {
        return [
            'marketplace_sync_failed_7d' => Schema::hasTable('channel_sync_logs') ? DB::table('channel_sync_logs')->where('status', 'failed')->where('created_at', '>=', now()->subDays(7))->count() : 0,
            'payments_need_review' => DB::table('payment_gateway_charges')->where('status', 'needs_review')->count(),
            'domains_pending_7d' => DB::table('custom_domains')->where('status', '!=', 'active')->where('created_at', '<', now()->subDays(7))->count(),
            'failed_jobs' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0,
            'wa_outbound_30d' => DB::table('inbox_messages')->where('direction', 'out')->where('created_at', '>=', now()->subDays(30))->count(),
        ];
    }

    /**
     * Skor kesehatan 0-100: frekuensi pakai (40), kerapian data (25), tiket terbuka (20), keterlambatan bayar (15).
     *
     * @return list<array<string, mixed>>
     */
    public static function health(): array
    {
        $tenants = DB::table('tenants')->whereNull('deleted_at')->where('status', 'active')->get(['id', 'name', 'plan', 'plan_expires_at', 'created_at']);
        $days = DB::table('sales')->where('status', 'completed')->where('sold_at', '>=', now()->subDays(30))->selectRaw('tenant_id, substr(sold_at, 1, 10) as d')->groupBy('tenant_id', 'd')->get()->groupBy('tenant_id')->map->count();
        $lastSale = DB::table('sales')->where('status', 'completed')->groupBy('tenant_id')->selectRaw('tenant_id, max(sold_at) as last_sale')->pluck('last_sale', 'tenant_id');
        $closed = DB::table('accounting_periods')->where('status', 'closed')->where('ends_on', '>=', now()->subDays(60)->toDateString())->distinct()->pluck('tenant_id')->flip();
        $counted = DB::table('stock_counts')->where('status', 'approved')->where('approved_at', '>=', now()->subDays(60))->distinct()->pluck('tenant_id')->flip();
        $tickets = DB::table('support_tickets')->whereIn('status', ['open', 'in_progress'])->groupBy('tenant_id')->selectRaw('tenant_id, count(*) as total')->pluck('total', 'tenant_id');

        $rows = [];
        foreach ($tenants as $tenant) {
            $frequency = min(1, ($days[$tenant->id] ?? 0) / 15) * 40;
            $tidy = ((isset($closed[$tenant->id]) ? 0.5 : 0) + (isset($counted[$tenant->id]) ? 0.5 : 0)) * 25;
            $ticketPart = (1 - min(1, ($tickets[$tenant->id] ?? 0) / 3)) * 20;
            $late = $tenant->plan !== 'free' && $tenant->plan_expires_at !== null && Carbon::parse($tenant->plan_expires_at)->lt(now());
            $score = (int) round($frequency + $tidy + $ticketPart + ($late ? 0 : 15));
            $idle = isset($lastSale[$tenant->id]) ? (int) Carbon::parse($lastSale[$tenant->id])->diffInDays(now()) : null;
            $old = Carbon::parse($tenant->created_at)->lt(now()->subDays(14));
            $rows[] = ['id' => $tenant->id, 'name' => $tenant->name, 'plan' => $tenant->plan, 'score' => $score, 'active_days' => (int) ($days[$tenant->id] ?? 0), 'idle_days' => $idle, 'open_tickets' => (int) ($tickets[$tenant->id] ?? 0),
                'late' => $late, 'at_risk' => $old && ($score < 40 || $idle === null || $idle >= 14)];
        }
        usort($rows, fn ($a, $b) => $a['score'] <=> $b['score']);

        return $rows;
    }
}
