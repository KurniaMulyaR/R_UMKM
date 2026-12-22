<?php

namespace App\Support;

use App\Http\Controllers\CustomerController;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Angka bisnis yang dipakai bersama dashboard dan Asisten AI, supaya jawaban AI selalu sama dengan laporan.
 */
class BusinessMetrics
{
    private const COUNTED_STATUSES = ['posted', 'reversed'];

    /** Penjualan selesai di satu outlet pada rentang tanggal (zona waktu tenant sudah diterapkan oleh pemanggil). */
    public static function salesInRange(string $tenantId, string $outletId, string $from, string $to): Builder
    {
        return DB::table('sales')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->where('status', 'completed')
            ->whereDate('sold_at', '>=', $from)->whereDate('sold_at', '<=', $to);
    }

    /**
     * Untung kotor = penjualan bersih dikurangi HPP, setelah retur: refund mengurangi omzet, barang retur yang masuk stok
     * mengembalikan HPP-nya (restock_value). Retur dikaitkan ke tanggal penjualan asli, sama seperti omzet.
     */
    public static function grossProfit(string $tenantId, string $outletId, string $from, string $to): float
    {
        $items = (float) DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.tenant_id', $tenantId)->where('sales.outlet_id', $outletId)->where('sales.status', 'completed')
            ->whereDate('sales.sold_at', '>=', $from)->whereDate('sales.sold_at', '<=', $to)
            ->sum(DB::raw('sale_items.line_total - sale_items.unit_cost_snapshot * sale_items.quantity'));
        $returns = DB::table('sale_returns')->join('sales', 'sales.id', '=', 'sale_returns.sale_id')
            ->where('sales.tenant_id', $tenantId)->where('sales.outlet_id', $outletId)->where('sales.status', 'completed')->where('sale_returns.status', 'completed')
            ->whereDate('sales.sold_at', '>=', $from)->whereDate('sales.sold_at', '<=', $to)
            ->selectRaw('COALESCE(SUM(sale_returns.refund_total - sale_returns.tax_total), 0) as refunded, COALESCE(SUM(sale_returns.restock_value), 0) as restocked')->first();

        return round($items - (float) $returns->refunded + (float) $returns->restocked, 2);
    }

    /**
     * @return array{revenue: float, transactions: int, average: float, gross_profit: float}
     */
    public static function salesSummary(string $tenantId, string $outletId, string $from, string $to): array
    {
        $revenue = round((float) self::salesInRange($tenantId, $outletId, $from, $to)->sum(DB::raw('grand_total - tax_total - returned_total + returned_tax_total')), 2);
        $count = self::salesInRange($tenantId, $outletId, $from, $to)->count();

        return ['revenue' => $revenue, 'transactions' => $count, 'average' => $count > 0 ? round($revenue / $count, 2) : 0.0, 'gross_profit' => self::grossProfit($tenantId, $outletId, $from, $to)];
    }

    /**
     * @return Collection<int, object{date: string, revenue: float, transactions: int}>
     */
    public static function dailyTrend(string $tenantId, string $outletId, string $from, string $to): Collection
    {
        return self::salesInRange($tenantId, $outletId, $from, $to)->selectRaw('DATE(sold_at) as day, SUM(grand_total - tax_total - returned_total + returned_tax_total) as revenue, COUNT(*) as transactions')
            ->groupByRaw('DATE(sold_at)')->orderBy('day')->get()->map(fn ($row) => (object) ['date' => (string) $row->day, 'revenue' => round((float) $row->revenue, 2), 'transactions' => (int) $row->transactions]);
    }

    /**
     * Produk terlaris menurut jumlah terjual atau omzet baris (belum dikurangi retur).
     *
     * @return Collection<int, object{name: string, quantity: float, revenue: float}>
     */
    public static function topProducts(string $tenantId, string $outletId, string $from, string $to, int $limit, string $orderBy): Collection
    {
        return DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.tenant_id', $tenantId)->where('sales.outlet_id', $outletId)->where('sales.status', 'completed')->where('sale_items.line_type', 'product')
            ->whereDate('sales.sold_at', '>=', $from)->whereDate('sales.sold_at', '<=', $to)
            ->groupBy('sale_items.name_snapshot')->selectRaw('sale_items.name_snapshot as name, SUM(sale_items.quantity) as quantity, SUM(sale_items.line_total) as revenue')
            ->orderByDesc($orderBy === 'omzet' ? 'revenue' : 'quantity')->orderBy('name')->limit(max(1, min($limit, 20)))->get()
            ->map(fn ($row) => (object) ['name' => (string) $row->name, 'quantity' => round((float) $row->quantity, 2), 'revenue' => round((float) $row->revenue, 2)]);
    }

    /**
     * Produk yang stoknya sudah sama dengan atau di bawah batas minimum di outlet.
     *
     * @return Collection<int, object{name: string, stock: float, minimum: float}>
     */
    public static function lowStock(string $tenantId, string $outletId, int $limit): Collection
    {
        return DB::table('products')->join('product_variants', 'product_variants.product_id', '=', 'products.id')
            ->leftJoin('stock_balances', function ($join) use ($outletId) {
                $join->on('stock_balances.product_variant_id', '=', 'product_variants.id')->where('stock_balances.outlet_id', '=', $outletId);
            })->where('products.tenant_id', $tenantId)->where('products.is_active', true)->where('products.track_stock', true)->where('product_variants.is_active', true)->whereNull('products.deleted_at')
            ->whereRaw('COALESCE(stock_balances.quantity_on_hand, 0) <= COALESCE(products.min_stock, 0)')
            ->select('products.name', 'products.min_stock', 'stock_balances.quantity_on_hand')->orderBy('products.name')->limit(max(1, min($limit, 30)))->get()
            ->map(fn ($row) => (object) ['name' => (string) $row->name, 'stock' => round((float) ($row->quantity_on_hand ?? 0), 2), 'minimum' => round((float) ($row->min_stock ?? 0), 2)]);
    }

    /**
     * @return array{receivable: float, receivableCustomers: int, payable: float, inventory: float}
     */
    public static function financialPosition(string $tenantId, string $outletId): array
    {
        $receivables = CustomerController::openReceivables($tenantId);
        $payable = (float) DB::table('supplier_bills')->where('tenant_id', $tenantId)->whereNotIn('status', ['draft', 'cancelled'])->where('balance_due', '>', 0.004)->sum('balance_due');
        $inventory = (float) DB::table('stock_balances')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)->sum('inventory_value');

        return ['receivable' => round((float) $receivables->sum('outstanding'), 2), 'receivableCustomers' => $receivables->pluck('customer_id')->unique()->count(),
            'payable' => round($payable, 2), 'inventory' => round($inventory, 2)];
    }

    /**
     * Laba rugi dari jurnal (semua outlet), sama dengan halaman laporan laba rugi.
     *
     * @return array{revenue: float, cost_of_sales: float, operating: float, net_profit: float, top_expenses: list<array{name: string, amount: float}>}
     */
    public static function profitLoss(string $tenantId, string $from, string $to): array
    {
        $rows = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('chart_of_accounts', 'chart_of_accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_lines.tenant_id', $tenantId)->whereIn('journal_entries.status', self::COUNTED_STATUSES)
            ->whereBetween('journal_entries.entry_date', [$from, $to])->whereIn('chart_of_accounts.account_type', ['revenue', 'expense'])
            ->groupBy('chart_of_accounts.code', 'chart_of_accounts.name', 'chart_of_accounts.account_type')->orderBy('chart_of_accounts.code')
            ->selectRaw('chart_of_accounts.code as code, chart_of_accounts.name as name, chart_of_accounts.account_type as type, SUM(journal_lines.debit) as debit, SUM(journal_lines.credit) as credit')->get()
            ->map(function ($row) {
                $row->amount = $row->type === 'revenue' ? (float) $row->credit - (float) $row->debit : (float) $row->debit - (float) $row->credit;

                return $row;
            })->filter(fn ($row) => abs($row->amount) > 0.004)->values();
        $revenue = (float) $rows->where('type', 'revenue')->sum('amount');
        $cost = (float) $rows->filter(fn ($row) => $row->type === 'expense' && str_starts_with($row->code, '5'))->sum('amount');
        $operatingRows = $rows->filter(fn ($row) => $row->type === 'expense' && ! str_starts_with($row->code, '5'));
        $operating = (float) $operatingRows->sum('amount');

        return ['revenue' => round($revenue, 2), 'cost_of_sales' => round($cost, 2), 'operating' => round($operating, 2), 'net_profit' => round($revenue - $cost - $operating, 2),
            'top_expenses' => $operatingRows->sortByDesc('amount')->take(5)->map(fn ($row) => ['name' => (string) $row->name, 'amount' => round((float) $row->amount, 2)])->values()->all()];
    }
}
