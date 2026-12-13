<?php

namespace App\Http\Controllers;

use App\Models\AccountingPeriod;
use App\Support\StockBatches;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class BatchController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $today = Carbon::now($tenant->timezone)->startOfDay();
        $days = in_array((int) $request->query('days'), [7, 30, 60], true) ? (int) $request->query('days') : 30;

        $batches = DB::table('stock_batches')->join('product_variants', 'product_variants.id', '=', 'stock_batches.product_variant_id')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->join('units', 'units.id', '=', 'products.base_unit_id')->where('stock_batches.tenant_id', $tenant->id)->where('stock_batches.outlet_id', $outlet->id)->where('stock_batches.quantity', '>', 0)
            ->orderByRaw('stock_batches.expires_on is null')->orderBy('stock_batches.expires_on')->orderBy('products.name')
            ->get(['stock_batches.id', 'stock_batches.batch_number', 'stock_batches.expires_on', 'stock_batches.quantity', 'stock_batches.unit_cost', 'products.name', 'units.symbol'])
            ->map(function ($batch) use ($today) {
                $batch->days_left = $batch->expires_on ? (int) $today->diffInDays(Carbon::parse($batch->expires_on)->startOfDay(), false) : null;
                $batch->value = round((float) $batch->quantity * (float) $batch->unit_cost, 2);

                return $batch;
            });

        $drift = DB::table('stock_balances')->join('product_variants', 'product_variants.id', '=', 'stock_balances.product_variant_id')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('stock_balances.tenant_id', $tenant->id)->where('stock_balances.outlet_id', $outlet->id)->where('products.track_batch', true)
            ->get(['products.name', 'stock_balances.product_variant_id', 'stock_balances.quantity_on_hand'])
            ->map(function ($row) use ($tenant, $outlet) {
                $row->batch_total = (float) DB::table('stock_batches')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('product_variant_id', $row->product_variant_id)->sum('quantity');

                return $row;
            })->filter(fn ($row) => abs((float) $row->quantity_on_hand - $row->batch_total) > 0.0001)->values();

        return view('batches.index', [
            'expired' => $batches->filter(fn ($batch) => $batch->days_left !== null && $batch->days_left < 0)->values(),
            'expiring' => $batches->filter(fn ($batch) => $batch->days_left !== null && $batch->days_left >= 0 && $batch->days_left <= $days)->values(),
            'all' => $batches, 'drift' => $drift, 'days' => $days,
            'allowExpiredSale' => StockBatches::allowExpiredSale($tenant),
        ]);
    }

    public function track(Request $request, string $productId): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['track' => ['required', 'boolean']]);
        $product = DB::table('products')->leftJoin('product_categories', 'product_categories.id', '=', 'products.category_id')->where('products.tenant_id', $tenant->id)->where('products.id', $productId)->where('products.track_stock', true)->whereNull('products.deleted_at')->select('products.*', 'product_categories.name as category_name')->first();
        abort_unless($product !== null, 404);
        if (! $data['track'] && StockBatches::categoryRequiresExpiry($product->category_name)) {
            throw ValidationException::withMessages(['track' => 'Pelacakan kedaluwarsa wajib untuk kategori makanan/minuman.']);
        }
        $now = now($tenant->timezone);
        DB::transaction(function () use ($tenant, $productId, $data, $now) {
            $data['track'] ? StockBatches::enable($tenant->id, $productId, $now) : StockBatches::disable($tenant->id, $productId, $now);
        });

        return back()->with('success', $data['track'] ? 'Batch dilacak. Stok yang ada dicatat sebagai batch "AWAL" tanpa tanggal kedaluwarsa; isi batch baru saat menerima barang.' : 'Pelacakan batch dimatikan untuk produk ini.');
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        abort_unless($request->attributes->get('role_key') === 'owner', 403, 'Hanya pemilik yang bisa mengubah pengaturan ini.');
        $settings = json_decode((string) ($tenant->settings ?? '{}'), true) ?: [];
        $settings['batches'] = ['allow_expired_sale' => $request->boolean('allow_expired_sale')];
        DB::table('tenants')->where('id', $tenant->id)->update(['settings' => json_encode($settings), 'updated_at' => now()]);

        return back()->with('success', 'Pengaturan batch disimpan.');
    }

    /**
     * Buang barang kedaluwarsa: stok berkurang, batch berkurang, jurnal Dr Selisih Persediaan / Cr Persediaan.
     */
    public function writeOff(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['quantity' => ['nullable', 'numeric', 'gt:0', 'max:999999999'], 'note' => ['nullable', 'string', 'max:300']]);

        DB::transaction(function () use ($tenant, $outlet, $id, $data) {
            $now = now($tenant->timezone);
            AccountingPeriod::assertOpen($tenant->id, $now);
            $batch = DB::table('stock_batches')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('id', $id)->lockForUpdate()->first();
            abort_unless($batch && (float) $batch->quantity > 0, 404);
            $quantity = round(isset($data['quantity']) ? (float) $data['quantity'] : (float) $batch->quantity, 4);
            if ($quantity > (float) $batch->quantity + 0.00001) {
                throw ValidationException::withMessages(['quantity' => 'Jumlah melebihi sisa batch.']);
            }
            $balance = DB::table('stock_balances')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('product_variant_id', $batch->product_variant_id)->lockForUpdate()->first();
            if (! $balance || (float) $balance->quantity_on_hand + 0.00001 < $quantity) {
                throw ValidationException::withMessages(['quantity' => 'Stok varian ini lebih kecil dari jumlah yang dibuang. Cek selisih batch.']);
            }
            $cost = (float) $balance->average_cost;
            $value = round($quantity * $cost, 2);
            $movementId = (string) Str::uuid();
            $reason = 'Kedaluwarsa batch '.$batch->batch_number.($data['note'] ?? '' ? ': '.$data['note'] : '');
            DB::table('stock_movements')->insert(['id' => $movementId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'product_variant_id' => $batch->product_variant_id, 'occurred_at' => $now,
                'movement_type' => 'expired_writeoff', 'quantity_delta' => -$quantity, 'unit_cost' => $cost, 'value_delta' => -$value, 'source_type' => 'stock_batch', 'source_id' => $batch->id,
                'idempotency_key' => 'expired-writeoff:'.$movementId, 'created_by_user_id' => auth()->id(), 'reason' => $reason, 'created_at' => $now, 'updated_at' => $now]);
            $newQuantity = round((float) $balance->quantity_on_hand - $quantity, 4);
            $newValue = max(0.0, round((float) $balance->inventory_value - $value, 2));
            DB::table('stock_balances')->where('id', $balance->id)->update(['quantity_on_hand' => $newQuantity, 'inventory_value' => $newValue,
                'average_cost' => $newQuantity > 0 ? round($newValue / $newQuantity, 2) : $balance->average_cost, 'version' => $balance->version + 1, 'updated_at' => $now]);
            DB::table('stock_batches')->where('id', $batch->id)->update(['quantity' => round((float) $batch->quantity - $quantity, 4), 'updated_at' => $now]);
            DB::table('stock_batch_movements')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'stock_batch_id' => $batch->id, 'stock_movement_id' => $movementId, 'origin_movement_id' => null,
                'quantity_delta' => -$quantity, 'created_at' => $now, 'updated_at' => $now]);

            if ($value > 0) {
                $entryId = (string) Str::uuid();
                DB::table('journal_entries')->insert(['id' => $entryId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'entry_number' => 'EXP-'.Str::upper(Str::random(8)), 'entry_date' => $now->toDateString(), 'status' => 'posted',
                    'description' => 'Barang kedaluwarsa batch '.$batch->batch_number, 'source_type' => 'expired_writeoff', 'source_id' => $movementId, 'idempotency_key' => 'expired-writeoff:'.$movementId.':journal',
                    'posted_at' => $now, 'posted_by_user_id' => auth()->id(), 'created_by_user_id' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);
                foreach ([['5020', 'Selisih Persediaan', 'expense', 'debit', $value, 0], ['1100', 'Persediaan', 'asset', 'debit', 0, $value]] as [$code, $name, $type, $normal, $debit, $credit]) {
                    DB::table('journal_lines')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'journal_entry_id' => $entryId, 'account_id' => $this->account($tenant->id, $code, $name, $type, $normal, $now),
                        'outlet_id' => $outlet->id, 'product_variant_id' => $batch->product_variant_id, 'description' => 'Barang kedaluwarsa batch '.$batch->batch_number, 'debit' => $debit, 'credit' => $credit, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
            DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'actor_user_id' => auth()->id(), 'action' => 'stock.expired_writeoff', 'subject_type' => 'stock_batch',
                'subject_id' => $batch->id, 'after' => json_encode(['quantity' => $quantity, 'value' => $value, 'batch' => $batch->batch_number]), 'occurred_at' => $now]);
        }, attempts: 3);

        return back()->with('success', 'Barang kedaluwarsa dibuang. Stok berkurang dan jurnal selisih persediaan tercatat.');
    }

    private function account(string $tenantId, string $code, string $name, string $type, string $normal, $now): string
    {
        $account = DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->where('code', $code)->first();
        if ($account) {
            return $account->id;
        }
        $id = (string) Str::uuid();
        DB::table('chart_of_accounts')->insert(['id' => $id, 'tenant_id' => $tenantId, 'code' => $code, 'name' => $name, 'account_type' => $type, 'normal_balance' => $normal,
            'is_system' => true, 'allow_manual_posting' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);

        return $id;
    }
}
