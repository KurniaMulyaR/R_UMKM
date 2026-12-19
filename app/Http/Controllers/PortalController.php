<?php

namespace App\Http\Controllers;

use App\Services\XenditClient;
use App\Support\PortalLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use RuntimeException;

class PortalController extends Controller
{
    private const EXPIRY_MINUTES = 15;

    public function show(string $token): View
    {
        [$link, $sale] = $this->resolve($token);
        $tenant = DB::table('tenants')->where('id', $link->tenant_id)->first();
        $outlet = DB::table('outlets')->where('id', $sale->outlet_id)->first();
        $customer = DB::table('customers')->where('id', $sale->customer_id)->first(['name']);
        $items = DB::table('sale_items')->where('tenant_id', $tenant->id)->where('sale_id', $sale->id)->orderBy('created_at')
            ->get(['name_snapshot', 'variant_snapshot', 'quantity', 'unit_price', 'line_total']);
        $payments = DB::table('payment_allocations')->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->where('payment_allocations.tenant_id', $tenant->id)->where('payment_allocations.sale_id', $sale->id)
            ->orderBy('payments.created_at')->get(['payments.received_at', 'payments.method', 'payment_allocations.amount']);
        $gatewayReady = DB::table('payment_gateway_settings')->where('tenant_id', $tenant->id)->where('provider', 'xendit')->where('is_active', true)->whereNotNull('secret_key')->exists();

        DB::table('customer_portal_links')->where('id', $link->id)->update(['last_viewed_at' => now(), 'view_count' => DB::raw('view_count + 1')]);

        return view('portal.show', [
            'token' => $token, 'tenant' => $tenant, 'outlet' => $outlet, 'customer' => $customer, 'sale' => $sale, 'items' => $items,
            'payments' => $payments, 'balance' => PortalLinks::balanceDue($sale), 'canPay' => $gatewayReady && PortalLinks::balanceDue($sale) >= 1,
        ]);
    }

    public function charge(Request $request, string $token): JsonResponse
    {
        [$link, $sale] = $this->resolve($token);
        $data = $request->validate(['amount' => ['nullable', 'numeric', 'gt:0']]);
        $balance = PortalLinks::balanceDue($sale);
        $amount = round((float) ($data['amount'] ?? $balance), 2);
        if ($balance < 1) {
            return response()->json(['message' => 'Tagihan ini sudah lunas.'], 422);
        }
        if ($amount > $balance) {
            return response()->json(['message' => 'Nominal melebihi sisa tagihan.'], 422);
        }
        if ($amount < 1 || $amount > 10000000) {
            return response()->json(['message' => 'Nominal QRIS harus antara Rp 1 dan Rp 10.000.000.'], 422);
        }
        $setting = DB::table('payment_gateway_settings')->where('tenant_id', $link->tenant_id)->where('provider', 'xendit')->where('is_active', true)->first();
        if (! $setting || ! $setting->secret_key) {
            return response()->json(['message' => 'Pembayaran online belum diaktifkan oleh toko.'], 422);
        }

        $referenceId = 'rk-'.Str::uuid();
        $expiresAt = now()->addMinutes(self::EXPIRY_MINUTES);
        try {
            $qr = (new XenditClient(Crypt::decryptString($setting->secret_key)))->createDynamicQr($referenceId, $amount, $expiresAt->clone()->utc()->format('Y-m-d\TH:i:s\Z'));
        } catch (RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => 'QRIS belum bisa dibuat. Coba lagi sebentar.'], 502);
        }
        $id = (string) Str::uuid();
        DB::table('payment_gateway_charges')->insert([
            'id' => $id, 'tenant_id' => $link->tenant_id, 'outlet_id' => $sale->outlet_id, 'cashier_user_id' => null, 'provider' => 'xendit', 'reference_id' => $referenceId,
            'provider_qr_id' => $qr['qr_id'], 'amount' => $amount, 'status' => 'pending', 'qr_string' => $qr['qr_string'], 'expires_at' => $expiresAt,
            'sale_id' => $sale->id, 'portal_link_id' => $link->id, 'payload' => json_encode(['portal' => true]), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json([
            'id' => $id, 'qr_string' => $qr['qr_string'], 'amount' => $amount, 'expires_at' => $expiresAt->toIso8601String(),
            'status_url' => route('portal.charge.status', [$token, $id]),
        ]);
    }

    public function status(string $token, string $chargeId): JsonResponse
    {
        [$link] = $this->resolve($token);
        $charge = DB::table('payment_gateway_charges')->where('tenant_id', $link->tenant_id)->where('portal_link_id', $link->id)->where('id', $chargeId)->first();
        abort_unless($charge, 404);
        $status = $charge->status;
        if ($status === 'pending' && $charge->expires_at && now()->greaterThan($charge->expires_at)) {
            DB::table('payment_gateway_charges')->where('id', $charge->id)->where('status', 'pending')->update(['status' => 'expired', 'updated_at' => now()]);
            $status = 'expired';
        }

        return response()->json(['status' => $status === 'used' ? 'paid' : $status]);
    }

    /** @return array{0: object, 1: object} */
    private function resolve(string $token): array
    {
        $link = PortalLinks::findActive($token);
        abort_unless($link, 404, 'Tautan tidak berlaku atau sudah dicabut.');
        $sale = DB::table('sales')->where('tenant_id', $link->tenant_id)->where('id', $link->sale_id)->whereIn('status', ['completed', 'partially_returned'])->first();
        abort_unless($sale, 404, 'Tautan tidak berlaku atau sudah dicabut.');

        return [$link, $sale];
    }
}
