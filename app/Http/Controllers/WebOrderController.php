<?php

namespace App\Http\Controllers;

use App\Support\WebOrders;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class WebOrderController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $status = (string) $request->query('status', 'active');
        $orders = DB::table('web_orders')->where('tenant_id', $tenant->id)
            ->when($status === 'active', fn ($q) => $q->whereIn('status', ['new', 'confirmed', 'ready']))
            ->when(array_key_exists($status, WebOrders::STATUSES), fn ($q) => $q->where('status', $status))
            ->orderByRaw("case status when 'new' then 0 else 1 end")->orderByDesc('created_at')->paginate(20)->withQueryString();
        $items = DB::table('web_order_items')->whereIn('web_order_id', $orders->pluck('id'))->get()->groupBy('web_order_id');

        return view('weborders.index', ['orders' => $orders, 'items' => $items, 'status' => $status, 'statuses' => WebOrders::STATUSES, 'next' => WebOrders::NEXT,
            'newCount' => DB::table('web_orders')->where('tenant_id', $tenant->id)->where('status', 'new')->count()]);
    }

    /**
     * Menjadikan pesanan web sebagai penjualan POS lewat alur kasir yang sama (stok, jurnal, poin). Perlu shift terbuka.
     * Harga mengikuti harga POS saat ini; id transaksi dibuat dari id pesanan sehingga klik ganda tidak membuat dua penjualan.
     */
    public function convert(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $order = DB::table('web_orders')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($order !== null, 404);
        $data = $request->validate(['method' => ['required', 'in:cash,bank_transfer,qris_external'], 'cash_received' => ['nullable', 'numeric', 'min:0']]);
        if ($order->paid_at !== null) {
            $data['method'] = 'qris_external';
        }
        if ($order->sale_id !== null) {
            return back()->withErrors(['status' => 'Pesanan ini sudah dijadikan penjualan.']);
        }
        if (! in_array($order->status, ['confirmed', 'ready'], true)) {
            return back()->withErrors(['status' => 'Konfirmasi pesanan dulu sebelum dijadikan penjualan.']);
        }
        $lines = [];
        foreach (DB::table('web_order_items')->where('web_order_id', $id)->get() as $item) {
            $variantId = $item->product_id === null ? null : $this->variantFor($tenant->id, (string) $tenant->timezone, $item->product_id, (int) $item->unit_price);
            if ($variantId === null) {
                return back()->withErrors(['status' => $item->name.' sudah tidak dijual atau tidak punya harga aktif. Selesaikan pesanan ini manual.']);
            }
            $lines[] = ['variant_id' => $variantId, 'unit_id' => null, 'quantity' => $item->quantity];
        }
        $customerId = $order->customer_id ?? $this->customerFor($tenant->id, $order);
        $payload = ['client_transaction_id' => $this->transactionId($order->id), 'customer_id' => $customerId, 'notes' => 'Pesanan web '.$order->number, 'items' => PosController::normalizeItems($lines),
            'payments' => [['method' => $data['method'], 'amount' => (float) $order->total]], 'payments_follow_total' => true,
            'cash_received' => $data['method'] === 'cash' ? (float) ($data['cash_received'] ?? $order->total) : null];
        try {
            $saleId = app(PosController::class)->processCheckout($tenant, $outlet, $payload, $data['method'] === 'cash' ? (float) $order->total : 0.0);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }
        DB::table('payment_gateway_charges')->where('tenant_id', $tenant->id)->where('web_order_id', $id)->where('status', 'paid')->update(['status' => 'used', 'sale_id' => $saleId, 'updated_at' => now()]);
        DB::table('web_orders')->where('id', $id)->update(['sale_id' => $saleId, 'customer_id' => $customerId, 'status' => 'done', 'completed_at' => now(), 'handled_by_user_id' => auth()->id(), 'updated_at' => now()]);
        $grand = (float) DB::table('sales')->where('id', $saleId)->value('grand_total');
        $note = abs($grand - (float) $order->total) > 0.5 ? ' Total penjualan Rp '.number_format($grand, 0, ',', '.').' berbeda dari pesanan karena harga atau pajak POS saat ini.' : '';

        return back()->with('success', 'Pesanan '.$order->number.' dijadikan penjualan.'.$note);
    }

    private function transactionId(string $orderId): string
    {
        $hex = md5('weborder:'.$orderId);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-4'.substr($hex, 13, 3).'-a'.substr($hex, 17, 3).'-'.substr($hex, 20, 12);
    }

    private function variantFor(string $tenantId, string $timezone, string $productId, int $unitPrice): ?string
    {
        $now = now($timezone);
        $rows = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->join('product_prices', function ($join) use ($tenantId, $now) {
                $join->on('product_prices.product_variant_id', '=', 'product_variants.id')->on('product_prices.unit_id', '=', 'products.base_unit_id')
                    ->where('product_prices.tenant_id', $tenantId)->where('product_prices.price_type', 'retail')->where('product_prices.is_active', true)
                    ->where(fn ($q) => $q->whereNull('product_prices.valid_from')->orWhere('product_prices.valid_from', '<=', $now))
                    ->where(fn ($q) => $q->whereNull('product_prices.valid_until')->orWhere('product_prices.valid_until', '>=', $now));
            })
            ->where('products.tenant_id', $tenantId)->where('products.id', $productId)->where('products.is_active', true)->whereNull('products.deleted_at')->where('product_variants.is_active', true)
            ->orderBy('product_prices.price')->get(['product_variants.id', 'product_prices.price']);

        return ($rows->first(fn ($r) => (int) round((float) $r->price) === $unitPrice) ?? $rows->first())?->id;
    }

    private function customerFor(string $tenantId, object $order): string
    {
        $local = '0'.substr($order->customer_phone, 2);
        $found = DB::table('customers')->where('tenant_id', $tenantId)->whereNull('deleted_at')->whereIn('phone', [$order->customer_phone, $local, '+'.$order->customer_phone])->value('id');
        if ($found !== null) {
            return $found;
        }
        $id = (string) Str::uuid();
        DB::table('customers')->insert(['id' => $id, 'tenant_id' => $tenantId, 'name' => $order->customer_name, 'phone' => $order->customer_phone, 'notes' => 'Dari pesanan toko online', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $order = DB::table('web_orders')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($order !== null, 404);
        $data = $request->validate(['status' => ['required', 'in:'.implode(',', array_keys(WebOrders::STATUSES))], 'owner_note' => ['nullable', 'string', 'max:300']]);
        if ($data['status'] !== $order->status && ! in_array($data['status'], WebOrders::NEXT[$order->status] ?? [], true)) {
            return back()->withErrors(['status' => 'Status tidak bisa diubah dari '.WebOrders::STATUSES[$order->status].' ke '.WebOrders::STATUSES[$data['status']].'.']);
        }
        if ($data['status'] === 'cancelled' && $order->paid_at !== null) {
            return back()->withErrors(['status' => 'Pesanan ini sudah dibayar lewat QRIS. Pakai tombol Refund QRIS (atau tandai sudah dikembalikan manual) agar dana kembali ke pembeli.']);
        }
        $changed = $data['status'] !== $order->status;
        DB::table('web_orders')->where('id', $id)->update([
            'status' => $data['status'], 'owner_note' => $data['owner_note'] ?? $order->owner_note, 'handled_by_user_id' => $changed ? auth()->id() : $order->handled_by_user_id,
            'confirmed_at' => $data['status'] === 'confirmed' ? now() : $order->confirmed_at, 'completed_at' => in_array($data['status'], ['done', 'cancelled'], true) ? now() : $order->completed_at, 'updated_at' => now(),
        ]);

        return back()->with('success', 'Pesanan '.$order->number.' diperbarui.');
    }

    public function refund(Request $request, string $id): RedirectResponse
    {
        return $this->doRefund($request, $id, false);
    }

    public function refundManual(Request $request, string $id): RedirectResponse
    {
        return $this->doRefund($request, $id, true);
    }

    private function doRefund(Request $request, string $id, bool $manual): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $order = DB::table('web_orders')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($order !== null, 404);
        $result = WebOrders::refund($order, (string) auth()->id(), $manual);

        return $result['ok'] ? back()->with('success', $result['message']) : back()->withErrors(['status' => $result['message']]);
    }
}
