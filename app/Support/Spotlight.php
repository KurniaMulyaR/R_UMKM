<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Campaign Sorotan UMKM Terbaik: persetujuan opt-in, penilaian bulanan per jenis usaha dan kelas ukuran
 * (pertumbuhan dan konsistensi, bukan omzet mentah), deteksi kecurangan, dan penyusunan bahan promosi.
 */
class Spotlight
{
    public const CONSENT_VERSION = '2026-12';

    public const CONSENT_TEXT = 'Saya mengizinkan R Tech menampilkan toko saya dalam campaign "Sorotan UMKM Terbaik" (halaman Toko Pilihan, media sosial R Tech, dan buletin) sesuai pilihan di bawah. Saya bisa menarik izin ini kapan saja dan materi akan diturunkan.';

    public const SIZE_CLASSES = ['mikro' => 'Mikro (omzet bersih bulanan di bawah Rp 10 juta)', 'kecil' => 'Kecil (Rp 10 juta sampai di bawah Rp 50 juta)', 'menengah' => 'Menengah (Rp 50 juta ke atas)'];

    public const MIN_SALES = 20;

    public const MIN_PREVIOUS_SALES = 5;

    public const BADGE_DAYS = 90;

    public static function defaultPeriod(): string
    {
        return now()->subMonthNoOverflow()->format('Y-m');
    }

    public static function consent(string $tenantId): ?object
    {
        return DB::table('spotlight_consents')->where('tenant_id', $tenantId)->whereNull('withdrawn_at')->first();
    }

    public static function hasBadge(string $tenantId): bool
    {
        if (self::consent($tenantId) === null) {
            return false;
        }

        return DB::table('spotlight_entries')->join('spotlight_campaigns', 'spotlight_campaigns.id', '=', 'spotlight_entries.campaign_id')
            ->where('spotlight_entries.tenant_id', $tenantId)->where('spotlight_entries.status', 'published')->where('spotlight_campaigns.status', 'published')
            ->where('spotlight_campaigns.published_at', '>=', now()->subDays(self::BADGE_DAYS))->exists();
    }

    public static function sizeClass(float $netRevenue): string
    {
        return $netRevenue < 10_000_000 ? 'mikro' : ($netRevenue < 50_000_000 ? 'kecil' : 'menengah');
    }

    /**
     * @return array<string, mixed>
     */
    public static function metrics(object $tenant, string $period): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $period.'-01', config('app.timezone'))->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $previousStart = $start->copy()->subMonthNoOverflow()->startOfMonth();
        $previousEnd = $previousStart->copy()->endOfMonth();
        $current = self::monthFigures($tenant->id, $start, $end);
        $previous = self::monthFigures($tenant->id, $previousStart, $previousEnd);
        $growth = $previous['net'] > 0 ? round(($current['net'] - $previous['net']) / $previous['net'] * 100, 2) : null;

        $days = $start->daysInMonth;
        $consistency = round(min(1, $current['active_days'] / $days), 4);
        $tidiness = (DB::table('accounting_periods')->where('tenant_id', $tenant->id)->where('status', 'closed')->whereDate('starts_on', '<=', $end)->whereDate('ends_on', '>=', $start)->exists() ? 0.5 : 0.0)
            + (DB::table('stock_counts')->where('tenant_id', $tenant->id)->where('status', 'approved')->whereBetween('approved_at', [$start, $end])->exists() ? 0.5 : 0.0);

        $flags = [];
        $attempts = $current['completed'] + $current['voided'];
        if ($attempts > 0 && $current['voided'] / $attempts > 0.15) {
            $flags[] = 'void_berlebihan';
        }
        if ($growth !== null && $growth > 300) {
            $flags[] = 'lonjakan_tidak_wajar';
        }
        if (self::selfPurchases($tenant->id, $start, $end) >= 3) {
            $flags[] = 'pembelian_ke_diri_sendiri';
        }
        if (self::repeatedIdenticalSales($tenant->id, $start, $end)) {
            $flags[] = 'transaksi_berulang_identik';
        }

        return [
            'net_revenue' => $current['net'], 'previous_net' => $previous['net'], 'growth_percent' => $growth, 'sales_count' => $current['completed'],
            'attempted_sales' => $current['completed'] + $current['voided'], 'previous_sales' => $previous['completed'],
            'repeat_customers' => $current['repeat_customers'], 'buyers' => $current['buyers'], 'consistency' => $consistency, 'tidiness' => $tidiness, 'flags' => $flags,
        ];
    }

    /**
     * Menilai satu toko untuk satu periode. Mengembalikan baris penilaian (belum diberi peringkat).
     *
     * @return array<string, mixed>
     */
    public static function assess(object $tenant, string $period): array
    {
        $m = self::metrics($tenant, $period);
        $niche = SiteBuilder::templateKeyFor($tenant->business_type);
        $base = ['tenant_id' => $tenant->id, 'period' => $period, 'niche' => $niche, 'size_class' => self::sizeClass($m['net_revenue']), 'score' => 0, 'growth_percent' => $m['growth_percent'],
            'net_revenue' => $m['net_revenue'], 'sales_count' => $m['sales_count'], 'repeat_customers' => $m['repeat_customers'], 'consistency' => $m['consistency'], 'tidiness' => $m['tidiness'],
            'flags' => json_encode($m['flags']), 'reason' => null];
        $enoughCurrentData = $m['sales_count'] >= self::MIN_SALES
            || ($m['flags'] !== [] && $m['attempted_sales'] >= self::MIN_SALES);
        if (! $enoughCurrentData || $m['previous_sales'] < self::MIN_PREVIOUS_SALES) {
            return $base + ['status' => 'ineligible', 'reason' => 'Belum memenuhi syarat data: minimal '.self::MIN_SALES.' transaksi bulan ini dan '.self::MIN_PREVIOUS_SALES.' transaksi bulan sebelumnya.'];
        }
        $growthPart = $m['growth_percent'] === null ? 0.0 : max(0.0, min(100.0, (float) $m['growth_percent'])) / 100;
        $repeatPart = $m['buyers'] > 0 ? min(1.0, ($m['repeat_customers'] / $m['buyers']) / 0.5) : 0.0;
        $score = round(40 * $growthPart + 25 * $repeatPart + 20 * $m['consistency'] + 15 * $m['tidiness'], 2);

        return ['score' => $score, 'status' => $m['flags'] === [] ? 'candidate' : 'flagged'] + $base;
    }

    /** Menjalankan penilaian untuk semua toko yang memberi izin, lalu menyusun peringkat per jenis usaha dan kelas ukuran. */
    public static function run(string $period): int
    {
        $tenants = DB::table('tenants')->join('spotlight_consents', 'spotlight_consents.tenant_id', '=', 'tenants.id')->whereNull('spotlight_consents.withdrawn_at')
            ->where('tenants.status', 'active')->whereNull('tenants.deleted_at')->get(['tenants.*']);
        $count = 0;
        foreach ($tenants as $tenant) {
            $existing = DB::table('spotlight_assessments')->where('tenant_id', $tenant->id)->where('period', $period)->first();
            if ($existing && in_array($existing->status, ['approved', 'rejected'], true)) {
                continue;
            }
            $row = self::assess($tenant, $period);
            if ($existing) {
                DB::table('spotlight_assessments')->where('id', $existing->id)->update($row + ['rank_in_group' => null, 'updated_at' => now()]);
            } else {
                DB::table('spotlight_assessments')->insert($row + ['id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
            }
            $count++;
        }
        self::rank($period);

        return $count;
    }

    /**
     * Menghitung ulang satu penilaian yang belum final (bukan disetujui/ditolak tim) dan mengembalikan ringkasan perubahan.
     */
    public static function reassess(object $assessment): string
    {
        if (in_array($assessment->status, ['approved', 'rejected'], true)) {
            return 'Penilaian sudah final oleh tim R Tech, jadi tidak dihitung ulang otomatis.';
        }
        $tenant = DB::table('tenants')->where('id', $assessment->tenant_id)->first();
        if (! $tenant) {
            return 'Toko tidak ditemukan.';
        }
        $row = self::assess($tenant, $assessment->period);
        DB::table('spotlight_assessments')->where('id', $assessment->id)->update($row + ['rank_in_group' => null, 'updated_at' => now()]);
        self::rank($assessment->period);

        return 'Dihitung ulang otomatis: status '.$assessment->status.' menjadi '.$row['status'].', skor '.number_format((float) $assessment->score, 2, ',', '').' menjadi '.number_format((float) $row['score'], 2, ',', '').'.';
    }

    public static function rank(string $period): void
    {
        $groups = DB::table('spotlight_assessments')->where('period', $period)->whereIn('status', ['candidate', 'approved'])->orderByDesc('score')->get()->groupBy(fn ($a) => $a->niche.'|'.$a->size_class);
        foreach ($groups as $rows) {
            foreach ($rows->values() as $index => $row) {
                DB::table('spotlight_assessments')->where('id', $row->id)->update(['rank_in_group' => $index + 1]);
            }
        }
    }

    public static function growthSentence(object $assessment): ?string
    {
        if ($assessment->growth_percent === null) {
            return null;
        }
        $month = Carbon::createFromFormat('Y-m', $assessment->period)->locale('id')->translatedFormat('F Y');

        return 'Omzet bersih naik '.rtrim(rtrim(number_format((float) $assessment->growth_percent, 1, ',', ''), '0'), ',').' persen pada '.$month.' dibanding bulan sebelumnya (data R Kasir).';
    }

    /** Bahan promosi: hanya memuat hal yang diizinkan toko dan angka yang dapat diverifikasi dari sistem. */
    public static function material(object $tenant, object $consent, object $assessment, string $theme): array
    {
        $parts = [$tenant->name.' terpilih sebagai '.$theme.' di R Kasir.'];
        if ($consent->allow_story && trim((string) $consent->story) !== '') {
            $parts[] = trim((string) $consent->story);
        }
        $showsGrowth = (bool) $consent->allow_growth && $assessment->growth_percent !== null && (float) $assessment->growth_percent > 0;
        if ($showsGrowth) {
            $parts[] = self::growthSentence($assessment);
        }
        $parts[] = '#RKasir #UMKM #TokoPilihan';

        return ['caption' => implode("\n\n", $parts), 'shows_growth' => $showsGrowth];
    }

    /**
     * Data poster: angka pertumbuhan hanya tampil bila toko mengizinkannya untuk entri ini.
     *
     * @return array<string, mixed>
     */
    public static function posterData(object $entry, string $tenantName): array
    {
        $campaign = DB::table('spotlight_campaigns')->where('id', $entry->campaign_id)->first();
        $assessment = $entry->assessment_id ? DB::table('spotlight_assessments')->where('id', $entry->assessment_id)->first() : null;

        return ['tenantName' => $tenantName, 'theme' => $campaign->theme ?? 'Toko Pilihan', 'headline' => $entry->poster_headline ?: 'Toko Pilihan R Kasir',
            'story' => $entry->story_text ? Str::limit($entry->story_text, 220, '…') : null, 'growth' => $entry->shows_growth && $assessment ? self::growthSentence($assessment) : null];
    }

    /** @return array{net: float, completed: int, voided: int, buyers: int, repeat_customers: int, active_days: int} */
    private static function monthFigures(string $tenantId, Carbon $start, Carbon $end): array
    {
        $sales = DB::table('sales')->where('tenant_id', $tenantId)->whereBetween('sold_at', [$start, $end])->whereIn('status', ['completed', 'voided'])->get(['status', 'grand_total', 'customer_id', 'sold_at']);
        $completed = $sales->where('status', 'completed');
        $refunds = (float) DB::table('sale_returns')->where('tenant_id', $tenantId)->where('status', 'completed')->whereBetween('returned_at', [$start, $end])->sum('refund_total');
        $perCustomer = $completed->whereNotNull('customer_id')->groupBy('customer_id')->map->count();

        return [
            'net' => round((float) $completed->sum('grand_total') - $refunds, 2), 'completed' => $completed->count(), 'voided' => $sales->where('status', 'voided')->count(),
            'buyers' => $perCustomer->count(), 'repeat_customers' => $perCustomer->filter(fn ($n) => $n >= 2)->count(),
            'active_days' => $completed->map(fn ($s) => substr((string) $s->sold_at, 0, 10))->unique()->count(),
        ];
    }

    private static function selfPurchases(string $tenantId, Carbon $start, Carbon $end): int
    {
        $staffPhones = DB::table('users')->join('tenant_user', 'tenant_user.user_id', '=', 'users.id')->where('tenant_user.tenant_id', $tenantId)->whereNotNull('users.phone')->pluck('users.phone')
            ->map(fn ($p) => InboxPhone::international((string) $p))->filter()->all();
        if ($staffPhones === []) {
            return 0;
        }
        $customerIds = DB::table('customers')->where('tenant_id', $tenantId)->whereNotNull('phone')->get(['id', 'phone'])
            ->filter(fn ($c) => in_array(InboxPhone::international((string) $c->phone), $staffPhones, true))->pluck('id')->all();
        if ($customerIds === []) {
            return 0;
        }

        return DB::table('sales')->where('tenant_id', $tenantId)->where('status', 'completed')->whereBetween('sold_at', [$start, $end])->whereIn('customer_id', $customerIds)->count();
    }

    private static function repeatedIdenticalSales(string $tenantId, Carbon $start, Carbon $end): bool
    {
        $groups = DB::table('sales')->where('tenant_id', $tenantId)->where('status', 'completed')->whereNotNull('customer_id')->whereBetween('sold_at', [$start, $end])->get(['customer_id', 'grand_total', 'sold_at'])
            ->groupBy(fn ($s) => $s->customer_id.'|'.(float) $s->grand_total.'|'.substr((string) $s->sold_at, 0, 10));

        return $groups->contains(fn ($rows) => $rows->count() >= 5);
    }
}
