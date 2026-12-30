<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pemeriksaan kejanggalan berbasis aturan pada data usaha sendiri. Hasilnya penanda "perlu dicek", bukan tuduhan:
 * setiap temuan membawa penjelasan angka dan tautan ke data asalnya.
 */
class AnomalyDetector
{
    public const DEFAULTS = ['discount_percent' => 30, 'cash_difference' => 10000, 'cost_rise_percent' => 15, 'stock_loss' => 100000];

    /**
     * @param  array{discount_percent?: int|float, cash_difference?: int|float, cost_rise_percent?: int|float, stock_loss?: int|float}  $thresholds
     * @return list<array{type: string, severity: string, title: string, detail: string, amount: float|null, url: string}>
     */
    public static function detect(object $tenant, string $outletId, string $from, string $to, array $thresholds = []): array
    {
        $t = array_merge(self::DEFAULTS, array_filter($thresholds, fn ($value) => $value !== null));
        $findings = array_merge(
            self::belowCostSales($tenant->id, $outletId, $from, $to),
            self::largeDiscounts($tenant->id, $outletId, $from, $to, (float) $t['discount_percent']),
            self::frequentVoids($tenant->id, $outletId, $from, $to),
            self::cashDifferences($tenant->id, $outletId, $from, $to, (float) $t['cash_difference']),
            self::stockLosses($tenant->id, $outletId, $from, $to, (float) $t['stock_loss']),
            self::purchaseCostRises($tenant->id, $outletId, $from, $to, (float) $t['cost_rise_percent']),
        );
        usort($findings, fn (array $a, array $b) => [$a['severity'] === 'tinggi' ? 0 : 1, -abs((float) ($a['amount'] ?? 0))] <=> [$b['severity'] === 'tinggi' ? 0 : 1, -abs((float) ($b['amount'] ?? 0))]);

        return $findings;
    }

    private static function rp(float $value): string
    {
        return 'Rp '.number_format($value, 0, ',', '.');
    }

    /**
     * @return list<array{type: string, severity: string, title: string, detail: string, amount: float|null, url: string}>
     */
    private static function belowCostSales(string $tenantId, string $outletId, string $from, string $to): array
    {
        $rows = DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')->where('sales.tenant_id', $tenantId)->where('sales.outlet_id', $outletId)->where('sales.status', 'completed')
            ->where('sale_items.line_type', 'product')->whereDate('sales.sold_at', '>=', $from)->whereDate('sales.sold_at', '<=', $to)
            ->whereRaw('sale_items.unit_cost_snapshot > 0 AND sale_items.line_total < sale_items.unit_cost_snapshot * sale_items.quantity - 0.5')
            ->groupBy('sale_items.product_id', 'sale_items.name_snapshot')
            ->selectRaw('sale_items.product_id as product_id, sale_items.name_snapshot as name, COUNT(*) as lines, SUM(sale_items.quantity) as qty, SUM(sale_items.unit_cost_snapshot * sale_items.quantity - sale_items.line_total) as loss')
            ->orderByDesc('loss')->limit(10)->get();

        return $rows->map(fn ($row) => ['type' => 'jual_di_bawah_modal', 'severity' => 'tinggi', 'title' => 'Dijual di bawah modal: '.$row->name,
            'detail' => "{$row->lines} baris penjualan ({$row->qty} unit) harganya di bawah modal, total selisih ".self::rp((float) $row->loss).'. Cek harga jual atau diskon yang dipakai.', 'amount' => round((float) $row->loss, 2),
            'url' => route('sales.index', ['from' => $from, 'to' => $to])])->all();
    }

    /**
     * @return list<array{type: string, severity: string, title: string, detail: string, amount: float|null, url: string}>
     */
    private static function largeDiscounts(string $tenantId, string $outletId, string $from, string $to, float $percent): array
    {
        $rows = DB::table('sales')->leftJoin('users', 'users.id', '=', 'sales.cashier_user_id')->where('sales.tenant_id', $tenantId)->where('sales.outlet_id', $outletId)->where('sales.status', 'completed')
            ->whereDate('sales.sold_at', '>=', $from)->whereDate('sales.sold_at', '<=', $to)->where('sales.subtotal', '>', 0)->where('sales.discount_total', '>', 0)
            ->whereRaw('sales.discount_total * 100 >= sales.subtotal * ?', [$percent])->orderByDesc('sales.discount_total')->limit(10)
            ->get(['sales.id', 'sales.sale_number', 'sales.subtotal', 'sales.discount_total', 'users.name as cashier']);

        return $rows->map(fn ($row) => ['type' => 'diskon_besar', 'severity' => 'sedang', 'title' => 'Diskon besar di '.$row->sale_number,
            'detail' => 'Diskon '.self::rp((float) $row->discount_total).' ('.round((float) $row->discount_total / (float) $row->subtotal * 100).'% dari '.self::rp((float) $row->subtotal).'), kasir '.($row->cashier ?? 'tidak diketahui').'.',
            'amount' => round((float) $row->discount_total, 2), 'url' => route('sales.show', $row->id)])->all();
    }

    /**
     * Kasir dengan pembatalan nota jauh di atas rata-rata toko.
     *
     * @return list<array{type: string, severity: string, title: string, detail: string, amount: float|null, url: string}>
     */
    private static function frequentVoids(string $tenantId, string $outletId, string $from, string $to): array
    {
        $rows = DB::table('sales')->leftJoin('users', 'users.id', '=', 'sales.cashier_user_id')->where('sales.tenant_id', $tenantId)->where('sales.outlet_id', $outletId)->whereIn('sales.status', ['completed', 'voided'])
            ->whereDate('sales.sold_at', '>=', $from)->whereDate('sales.sold_at', '<=', $to)->groupBy('sales.cashier_user_id', 'users.name')
            ->selectRaw("sales.cashier_user_id as id, users.name as cashier, COUNT(*) as total, SUM(CASE WHEN sales.status = 'voided' THEN 1 ELSE 0 END) as voids, SUM(CASE WHEN sales.status = 'voided' THEN sales.grand_total ELSE 0 END) as void_value")->get();
        $total = (int) $rows->sum('total');
        $overall = $total > 0 ? $rows->sum('voids') / $total : 0.0;
        $out = [];
        foreach ($rows as $row) {
            $rate = $row->total > 0 ? $row->voids / $row->total : 0.0;
            if ($row->voids >= 3 && $rate >= 0.1 && $rate >= 2 * $overall) {
                $out[] = ['type' => 'void_banyak', 'severity' => 'sedang', 'title' => 'Banyak nota dibatalkan: '.($row->cashier ?? 'kasir tidak diketahui'),
                    'detail' => "{$row->voids} dari {$row->total} nota (".round($rate * 100).'%) dibatalkan, rata-rata toko '.round($overall * 100).'%. Nilai nota batal '.self::rp((float) $row->void_value).'. Cek alasan pembatalannya.',
                    'amount' => round((float) $row->void_value, 2), 'url' => route('sales.index', ['from' => $from, 'to' => $to, 'status' => 'voided'])];
            }
        }

        return $out;
    }

    /**
     * @return list<array{type: string, severity: string, title: string, detail: string, amount: float|null, url: string}>
     */
    private static function cashDifferences(string $tenantId, string $outletId, string $from, string $to, float $threshold): array
    {
        $rows = DB::table('cash_shifts')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('status', 'closed')
            ->get(['cashier_user_id', 'closed_at', 'cash_difference', 'expected_cash', 'counted_cash'])
            ->filter(fn ($row) => substr((string) $row->closed_at, 0, 10) >= $from
                && substr((string) $row->closed_at, 0, 10) <= $to
                && abs((float) $row->cash_difference) >= $threshold)
            ->sortByDesc(fn ($row) => abs((float) $row->cash_difference))->take(10)->values();

        return $rows->map(function ($row) {
            $diff = (float) $row->cash_difference;
            $cashier = $row->cashier_user_id ? DB::table('users')->where('id', $row->cashier_user_id)->value('name') : null;

            return ['type' => 'selisih_kas', 'severity' => abs($diff) >= 100000 ? 'tinggi' : 'sedang', 'title' => 'Selisih kas '.($diff < 0 ? 'kurang ' : 'lebih ').self::rp(abs($diff)),
                'detail' => 'Shift '.($cashier ?? 'kasir tidak diketahui').' ditutup '.substr((string) $row->closed_at, 0, 10).': seharusnya '.self::rp((float) $row->expected_cash).', dihitung '.self::rp((float) $row->counted_cash).'.',
                'amount' => round($diff, 2), 'url' => route('shifts.index')];
        })->all();
    }

    /**
     * @return list<array{type: string, severity: string, title: string, detail: string, amount: float|null, url: string}>
     */
    private static function stockLosses(string $tenantId, string $outletId, string $from, string $to, float $threshold): array
    {
        $labels = ['count_adjustment' => 'selisih stok opname', 'expired_writeoff' => 'dibuang karena kedaluwarsa'];
        $movements = DB::table('stock_movements')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)
            ->whereIn('movement_type', array_keys($labels))->where('value_delta', '<', 0)
            ->get(['product_variant_id', 'movement_type', 'quantity_delta', 'value_delta', 'occurred_at'])
            ->filter(fn ($movement) => substr((string) $movement->occurred_at, 0, 10) >= $from
                && substr((string) $movement->occurred_at, 0, 10) <= $to);

        $rows = $movements->groupBy(fn ($movement) => $movement->product_variant_id.'|'.$movement->movement_type)
            ->map(function (Collection $group) {
                $first = $group->first();

                return (object) [
                    'variant_id' => $first->product_variant_id,
                    'type' => $first->movement_type,
                    'loss' => abs((float) $group->sum('value_delta')),
                    'qty' => abs((float) $group->sum('quantity_delta')),
                ];
            })
            ->filter(fn ($row) => $row->loss >= $threshold)
            ->sortByDesc('loss')->take(10)->values();

        if ($rows->isEmpty()) {
            return [];
        }

        $names = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->whereIn('product_variants.id', $rows->pluck('variant_id')->unique())
            ->pluck('products.name', 'product_variants.id');

        return $rows->map(fn ($row) => ['type' => 'kerugian_stok', 'severity' => (float) $row->loss >= $threshold * 5 ? 'tinggi' : 'sedang', 'title' => 'Stok hilang: '.($names[$row->variant_id] ?? 'Produk'),
            'detail' => rtrim(rtrim(number_format((float) $row->qty, 2, ',', '.'), '0'), ',').' unit hilang ('.($labels[$row->type] ?? $row->type).') senilai '.self::rp((float) $row->loss).'.', 'amount' => round((float) $row->loss, 2), 'url' => route('stock-counts.index')])->all();
    }

    /**
     * Harga beli terbaru di periode naik jauh dibanding pembelian sebelumnya untuk barang yang sama.
     *
     * @return list<array{type: string, severity: string, title: string, detail: string, amount: float|null, url: string}>
     */
    private static function purchaseCostRises(string $tenantId, string $outletId, string $from, string $to, float $percent): array
    {
        $inPeriod = DB::table('purchase_order_items')->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')->where('purchase_orders.tenant_id', $tenantId)->where('purchase_orders.outlet_id', $outletId)
            ->where('purchase_orders.status', '!=', 'cancelled')->whereNotNull('purchase_order_items.product_variant_id')->whereDate('purchase_orders.created_at', '>=', $from)->whereDate('purchase_orders.created_at', '<=', $to)->orderBy('purchase_orders.created_at')
            ->get(['purchase_order_items.product_variant_id as variant_id', 'purchase_order_items.name_snapshot as name', 'purchase_order_items.unit_cost', 'purchase_orders.id as order_id', 'purchase_orders.created_at'])
            ->groupBy('variant_id')->map(fn (Collection $group) => $group->last());
        $out = [];
        foreach ($inPeriod as $variantId => $latest) {
            $previous = DB::table('purchase_order_items')->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')->where('purchase_orders.tenant_id', $tenantId)->where('purchase_orders.status', '!=', 'cancelled')
                ->where('purchase_order_items.product_variant_id', $variantId)->where('purchase_orders.created_at', '<', $latest->created_at)->orderByDesc('purchase_orders.created_at')->value('purchase_order_items.unit_cost');
            if ($previous === null || (float) $previous <= 0) {
                continue;
            }
            $rise = ((float) $latest->unit_cost - (float) $previous) / (float) $previous * 100;
            if ($rise >= $percent) {
                $out[] = ['type' => 'harga_beli_naik', 'severity' => 'sedang', 'title' => 'Harga beli naik: '.$latest->name,
                    'detail' => 'Dari '.self::rp((float) $previous).' menjadi '.self::rp((float) $latest->unit_cost).' (naik '.round($rise).'%). Cek apakah harga jual perlu disesuaikan atau cari pemasok lain.',
                    'amount' => round(((float) $latest->unit_cost - (float) $previous), 2), 'url' => route('purchasing.show', $latest->order_id)];
            }
        }
        usort($out, fn (array $a, array $b) => $b['amount'] <=> $a['amount']);

        return array_slice($out, 0, 10);
    }
}
