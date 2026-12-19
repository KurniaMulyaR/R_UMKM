<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PosController;
use App\Support\ApiTokens;
use App\Support\DineIn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ApiV1Controller extends Controller
{
    public function products(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        [$page, $perPage] = $this->paging($request);
        $query = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')->join('units', 'units.id', '=', 'products.base_unit_id')
            ->where('product_variants.tenant_id', $tenant->id)->where('product_variants.is_active', true)->where('products.is_active', true)->whereNull('products.deleted_at')
            ->when($request->query('search'), fn ($q, $search) => $q->where(fn ($w) => $w->where('products.name', 'like', '%'.$search.'%')->orWhere('products.sku', 'like', '%'.$search.'%')->orWhere('product_variants.sku', 'like', '%'.$search.'%')));
        $total = (clone $query)->count();
        $rows = $query->orderBy('products.name')->orderBy('product_variants.name')->forPage($page, $perPage)
            ->get(['product_variants.id as variant_id', 'products.id as product_id', 'products.sku as product_sku', 'product_variants.sku as variant_sku', 'products.name', 'product_variants.name as variant_name', 'products.track_stock', 'units.id as unit_id', 'units.symbol as unit']);
        $now = now($tenant->timezone);
        $data = $rows->map(fn ($row) => [
            'variant_id' => $row->variant_id, 'product_id' => $row->product_id, 'sku' => $row->variant_sku ?: $row->product_sku, 'name' => $row->name,
            'variant' => $row->variant_name, 'unit' => $row->unit, 'unit_id' => $row->unit_id, 'track_stock' => (bool) $row->track_stock,
            'price' => DineIn::retailPrice($tenant->id, $outlet->id, $row->variant_id, $row->unit_id, $now),
        ])->all();

        return response()->json(['data' => $data, 'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total]]);
    }

    public function stock(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        [$page, $perPage] = $this->paging($request);
        $query = DB::table('stock_balances')->join('product_variants', 'product_variants.id', '=', 'stock_balances.product_variant_id')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('stock_balances.tenant_id', $tenant->id)->where('stock_balances.outlet_id', $outlet->id)
            ->when($request->query('variant_id'), fn ($q, $id) => $q->where('stock_balances.product_variant_id', $id));
        $total = (clone $query)->count();
        $rows = $query->orderBy('products.name')->forPage($page, $perPage)
            ->get(['stock_balances.product_variant_id as variant_id', 'products.name', 'product_variants.name as variant_name', 'stock_balances.quantity_on_hand', 'stock_balances.average_cost']);

        return response()->json([
            'data' => $rows->map(fn ($row) => ['variant_id' => $row->variant_id, 'name' => $row->name, 'variant' => $row->variant_name, 'quantity_on_hand' => (float) $row->quantity_on_hand, 'average_cost' => (float) $row->average_cost])->all(),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total],
        ]);
    }

    public function customers(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        [$page, $perPage] = $this->paging($request);
        $query = DB::table('customers')->where('tenant_id', $tenant->id)->whereNull('deleted_at')->where('is_active', true)
            ->when($request->query('search'), fn ($q, $search) => $q->where(fn ($w) => $w->where('name', 'like', '%'.$search.'%')->orWhere('phone', 'like', '%'.$search.'%')));
        $total = (clone $query)->count();
        $rows = $query->orderBy('name')->forPage($page, $perPage)->get(['id', 'code', 'name', 'phone', 'email', 'address']);

        return response()->json(['data' => $rows->all(), 'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total]]);
    }

    public function storeCustomer(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'phone' => ['nullable', 'string', 'max:32'], 'email' => ['nullable', 'email', 'max:255'], 'address' => ['nullable', 'string', 'max:1000']]);
        $id = (string) Str::uuid();
        DB::table('customers')->insert(['id' => $id, 'tenant_id' => $tenant->id, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()] + $data + ['phone' => null, 'email' => null, 'address' => null]);
        $this->audit($request, 'api.customer.created', 'customer', $id, ['name' => $data['name']]);

        return response()->json(['data' => ['id' => $id, 'name' => $data['name']]], 201);
    }

    public function sales(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        [$page, $perPage] = $this->paging($request);
        $query = DB::table('sales')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)
            ->when($request->query('customer_id'), fn ($q, $id) => $q->where('customer_id', $id))
            ->when($request->query('from'), fn ($q, $from) => $q->where('sold_at', '>=', \Illuminate\Support\Carbon::parse($from, $tenant->timezone)->startOfDay()))
            ->when($request->query('to'), fn ($q, $to) => $q->where('sold_at', '<=', \Illuminate\Support\Carbon::parse($to, $tenant->timezone)->endOfDay()));
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('sold_at')->forPage($page, $perPage)->get(['id', 'sale_number', 'customer_id', 'status', 'sold_at', 'grand_total', 'paid_total', 'returned_total']);

        return response()->json(['data' => $rows->map(fn ($sale) => $this->saleRow($sale))->all(), 'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total]]);
    }

    public function sale(Request $request, string $id): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $sale = DB::table('sales')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->where('id', $id)->first();
        abort_unless($sale, 404, 'Penjualan tidak ditemukan.');

        return response()->json(['data' => $this->saleRow($sale) + ['receipt' => app(PosController::class)->receiptPayload($tenant, $outlet, $sale->id)]]);
    }

    public function storeSale(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $key = trim((string) $request->header('Idempotency-Key', ''));
        if ($key === '' || strlen($key) > 120) {
            throw ValidationException::withMessages(['idempotency_key' => 'Header Idempotency-Key wajib diisi (maksimal 120 karakter).']);
        }
        $data = $request->validate([
            'customer_id' => ['nullable', 'uuid'], 'notes' => ['nullable', 'string', 'max:1000'], 'cash_received' => ['nullable', 'numeric', 'min:0'],
            'items' => ['required', 'array', 'min:1', 'max:100'], 'items.*.variant_id' => ['required', 'uuid'], 'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'], 'items.*.unit_id' => ['nullable', 'uuid'],
            'payments' => ['required', 'array', 'min:1', 'max:4'], 'payments.*.method' => ['required', 'in:cash,bank_transfer,qris_external,credit'], 'payments.*.amount' => ['required', 'numeric', 'gt:0'],
        ]);
        $data['client_transaction_id'] = ApiTokens::transactionId($tenant->id, $key);
        $pos = app(PosController::class);

        $existing = DB::table('sales')->where('tenant_id', $tenant->id)->where('client_transaction_id', $data['client_transaction_id'])->value('id');
        if ($existing) {
            return response()->json(['data' => ['id' => $existing, 'receipt' => $pos->receiptPayload($tenant, $outlet, $existing)], 'replayed' => true], 200);
        }
        $data['items'] = PosController::normalizeItems($data['items']);
        if (! empty($data['customer_id'])) {
            abort_unless(DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $data['customer_id'])->where('is_active', true)->exists(), 404, 'Pelanggan tidak ditemukan.');
        }
        if (collect($data['payments'])->contains(fn ($payment) => $payment['method'] === 'credit') && empty($data['customer_id'])) {
            throw ValidationException::withMessages(['customer_id' => 'Pilih pelanggan untuk transaksi kasbon.']);
        }
        $cashApplied = (float) collect($data['payments'])->where('method', 'cash')->sum(fn ($payment) => (float) $payment['amount']);
        if ($cashApplied > 0 && (float) ($data['cash_received'] ?? 0) < $cashApplied) {
            throw ValidationException::withMessages(['cash_received' => 'Uang diterima harus sama atau lebih besar dari pembayaran tunai.']);
        }

        $saleId = $pos->processCheckout($tenant, $outlet, $data, $cashApplied);
        $this->audit($request, 'api.sale.created', 'sale', $saleId, ['idempotency_key' => $key]);

        return response()->json(['data' => ['id' => $saleId, 'receipt' => $pos->receiptPayload($tenant, $outlet, $saleId)], 'replayed' => false], 201);
    }

    public function summary(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $from = \Illuminate\Support\Carbon::parse($request->query('from', now($tenant->timezone)->startOfMonth()->toDateString()), $tenant->timezone)->startOfDay();
        $to = \Illuminate\Support\Carbon::parse($request->query('to', now($tenant->timezone)->toDateString()), $tenant->timezone)->endOfDay();
        $totals = DB::table('sales')->where('tenant_id', $tenant->id)->where('outlet_id', $outlet->id)->whereIn('status', ['completed', 'partially_returned'])
            ->whereBetween('sold_at', [$from, $to])
            ->selectRaw('COUNT(*) as transactions, COALESCE(SUM(grand_total),0) as gross, COALESCE(SUM(returned_total),0) as returned, COALESCE(SUM(paid_total),0) as paid')->first();
        $net = (float) $totals->gross - (float) $totals->returned;

        return response()->json(['data' => [
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'transactions' => (int) $totals->transactions,
            'gross_sales' => (float) $totals->gross, 'returns' => (float) $totals->returned, 'net_sales' => $net,
            'paid' => (float) $totals->paid, 'receivable' => max(0.0, round($net - (float) $totals->paid, 2)),
        ]]);
    }

    public function openapi(): JsonResponse
    {
        return response()->json(\App\Support\OpenApiSpec::build(url('/api/v1')));
    }

    /** @return array{0: int, 1: int} */
    private function paging(Request $request): array
    {
        return [max(1, (int) $request->query('page', 1)), min(100, max(1, (int) $request->query('per_page', 50)))];
    }

    /** @return array<string, mixed> */
    private function saleRow(object $sale): array
    {
        return [
            'id' => $sale->id, 'sale_number' => $sale->sale_number, 'customer_id' => $sale->customer_id, 'status' => $sale->status,
            'sold_at' => $sale->sold_at ? \Illuminate\Support\Carbon::parse($sale->sold_at)->toIso8601String() : null,
            'grand_total' => (float) $sale->grand_total, 'paid_total' => (float) $sale->paid_total, 'returned_total' => (float) $sale->returned_total,
            'balance_due' => max(0.0, round((float) $sale->grand_total - (float) $sale->returned_total - (float) $sale->paid_total, 2)),
        ];
    }

    /** @param array<string, mixed> $after */
    private function audit(Request $request, string $action, string $subjectType, string $subjectId, array $after): void
    {
        $token = $request->attributes->get('api_token');
        DB::table('audit_logs')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $request->attributes->get('tenant')->id, 'outlet_id' => $request->attributes->get('outlet')->id,
            'actor_user_id' => auth()->id(), 'action' => $action, 'subject_type' => $subjectType, 'subject_id' => $subjectId,
            'after' => json_encode($after + ['api_token' => $token->name, 'api_token_id' => $token->id]), 'ip_address' => $request->ip(), 'occurred_at' => now(),
        ]);
    }
}
