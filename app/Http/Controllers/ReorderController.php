<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ReorderController extends Controller
{
    private const OPEN_ORDER_STATUSES = ['draft', 'ordered', 'partial', 'partially_received'];

    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $all = $this->rows($tenant->id, $outlet->id);
        $suppliers = DB::table('suppliers')->where('tenant_id', $tenant->id)->where('is_active', true)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']);

        return view('reorder.index', ['suggestions' => $all->where('suggested', '>', 0)->values(), 'products' => $all, 'suppliers' => $suppliers]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate([
            'rows' => ['required', 'array', 'max:500'], 'rows.*.min_stock' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'rows.*.max_stock' => ['nullable', 'numeric', 'min:0', 'max:999999999'], 'rows.*.supplier_id' => ['nullable', 'uuid'],
        ]);
        $supplierIds = DB::table('suppliers')->where('tenant_id', $tenant->id)->pluck('id')->all();
        foreach ($data['rows'] as $productId => $row) {
            $min = (float) ($row['min_stock'] ?? 0);
            $max = isset($row['max_stock']) && $row['max_stock'] !== '' ? (float) $row['max_stock'] : null;
            if ($max !== null && $max > 0 && $max < $min) {
                throw ValidationException::withMessages(['rows' => 'Batas maksimum tidak boleh lebih kecil dari batas minimum.']);
            }
            $supplierId = ! empty($row['supplier_id']) && in_array($row['supplier_id'], $supplierIds, true) ? $row['supplier_id'] : null;
            DB::table('products')->where('tenant_id', $tenant->id)->where('id', $productId)->where('track_stock', true)
                ->update(['min_stock' => $min, 'max_stock' => $max !== null && $max > 0 ? $max : null, 'preferred_supplier_id' => $supplierId, 'updated_at' => now()]);
        }

        return back()->with('success', 'Batas stok dan pemasok utama disimpan.');
    }

    public function createDrafts(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['items' => ['required', 'array', 'min:1', 'max:200'], 'items.*.selected' => ['nullable', 'boolean'], 'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999']]);
        $suggestions = $this->rows($tenant->id, $outlet->id)->keyBy('variant_id');

        $bySupplier = [];
        $skipped = 0;
        foreach ($data['items'] as $variantId => $item) {
            if (empty($item['selected'])) {
                continue;
            }
            $row = $suggestions->get($variantId);
            if (! $row || ! $row->supplier_id) {
                $skipped++;

                continue;
            }
            $bySupplier[$row->supplier_id][] = ['variant_id' => $variantId, 'quantity' => round((float) $item['quantity'], 4), 'unit_cost' => (float) $row->unit_cost];
        }
        if ($bySupplier === []) {
            throw ValidationException::withMessages(['items' => 'Pilih minimal satu barang yang punya pemasok utama.']);
        }

        $purchasing = app(PurchasingController::class);
        $created = DB::transaction(function () use ($purchasing, $tenant, $outlet, $bySupplier) {
            $ids = [];
            foreach ($bySupplier as $supplierId => $items) {
                $ids[] = $purchasing->createDraftOrder($tenant, $outlet, (string) $supplierId, $items);
            }

            return $ids;
        });

        $message = count($created).' draf pesanan beli dibuat. Tinjau lalu setujui di Pesanan beli; belum ada yang dikirim ke pemasok.';
        if ($skipped > 0) {
            $message .= ' '.$skipped.' barang dilewati karena belum punya pemasok utama.';
        }

        return redirect()->route('purchasing.index')->with('success', $message);
    }

    /**
     * Barang berstok dengan saldo, batas, pesanan yang masih jalan, dan saran jumlah pesan.
     *
     * @return Collection<int, \stdClass>
     */
    public function rows(string $tenantId, string $outletId): Collection
    {
        $incoming = DB::table('purchase_order_items')->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->where('purchase_orders.tenant_id', $tenantId)->where('purchase_orders.outlet_id', $outletId)->whereIn('purchase_orders.status', self::OPEN_ORDER_STATUSES)
            ->groupBy('purchase_order_items.product_variant_id')->selectRaw('purchase_order_items.product_variant_id as variant_id, SUM(CASE WHEN purchase_order_items.ordered_quantity > purchase_order_items.received_quantity THEN purchase_order_items.ordered_quantity - purchase_order_items.received_quantity ELSE 0 END) as qty')
            ->pluck('qty', 'variant_id');

        return DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->join('units', 'units.id', '=', 'products.base_unit_id')
            ->leftJoin('stock_balances', fn ($join) => $join->on('stock_balances.product_variant_id', '=', 'product_variants.id')->where('stock_balances.outlet_id', $outletId))
            ->leftJoin('suppliers', 'suppliers.id', '=', 'products.preferred_supplier_id')
            ->where('products.tenant_id', $tenantId)->where('products.track_stock', true)->where('products.is_active', true)->whereNull('products.deleted_at')->where('product_variants.is_active', true)
            ->orderBy('products.name')
            ->get(['products.id as product_id', 'product_variants.id as variant_id', 'products.name', 'products.sku', 'units.symbol', 'products.min_stock', 'products.max_stock', 'products.preferred_supplier_id as supplier_id',
                'suppliers.name as supplier_name', 'stock_balances.quantity_on_hand', 'stock_balances.average_cost', 'product_variants.cost_price'])
            ->map(function ($row) use ($incoming) {
                $row->on_hand = (float) ($row->quantity_on_hand ?? 0);
                $row->min = (float) ($row->min_stock ?? 0);
                $row->max = $row->max_stock !== null ? (float) $row->max_stock : null;
                $row->incoming = (float) ($incoming[$row->variant_id] ?? 0);
                $row->unit_cost = (float) ($row->average_cost ?? 0) > 0 ? (float) $row->average_cost : (float) ($row->cost_price ?? 0);
                $target = $row->max !== null && $row->max > $row->min ? $row->max : $row->min * 2;
                $row->suggested = $row->min > 0 && $row->on_hand + $row->incoming <= $row->min ? max(0.0, round($target - $row->on_hand - $row->incoming, 4)) : 0.0;

                return $row;
            });
    }
}
