<?php

namespace App\Http\Controllers;

use App\Support\PortalPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class XenditWebhookController extends Controller
{
    /** Statuses Xendit reports for a completed QR payment (v2 uses SUCCEEDED, legacy COMPLETED). */
    private const PAID_STATUSES = ['SUCCEEDED', 'COMPLETED'];

    public function __invoke(Request $request, string $tenantId): JsonResponse
    {
        $setting = DB::table('payment_gateway_settings')->where('tenant_id', $tenantId)->where('provider', 'xendit')->where('is_active', true)->first();
        $expected = $setting && $setting->callback_token ? Crypt::decryptString($setting->callback_token) : null;
        $received = (string) $request->header('x-callback-token', '');
        if (! $expected || ! hash_equals($expected, $received)) {
            return response()->json(['message' => 'Token callback tidak valid.'], 401);
        }

        $payload = $request->json()->all();
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        if (str_starts_with((string) ($payload['event'] ?? ''), 'refund')) {
            $this->applyRefundCallback($tenantId, $data);

            return response()->json(['message' => 'OK']);
        }
        $reference = $data['reference_id'] ?? ($data['qr_code']['external_id'] ?? ($data['external_id'] ?? null));
        $status = strtoupper((string) ($data['status'] ?? ''));
        if (! $reference || ! in_array($status, self::PAID_STATUSES, true)) {
            return response()->json(['message' => 'Diabaikan.']);
        }

        DB::transaction(function () use ($tenantId, $reference, $data, $payload) {
            $charge = DB::table('payment_gateway_charges')->where('tenant_id', $tenantId)->where('reference_id', $reference)->lockForUpdate()->first();
            if (! $charge || in_array($charge->status, ['paid', 'used', 'needs_review'], true)) {
                return;
            }
            $paidAmount = $data['amount'] ?? $data['request_amount'] ?? null;
            if ($paidAmount !== null && abs((float) $paidAmount - (float) $charge->amount) > 0.004) {
                DB::table('payment_gateway_charges')->where('id', $charge->id)->update(['status' => 'amount_mismatch', 'raw_callback' => json_encode($payload), 'updated_at' => now()]);

                return;
            }
            DB::table('payment_gateway_charges')->where('id', $charge->id)->update([
                'status' => 'paid', 'paid_at' => now(), 'provider_payment_id' => $data['id'] ?? null, 'raw_callback' => json_encode($payload), 'updated_at' => now(),
            ]);
            if ($charge->web_order_id) {
                \App\Support\WebOrders::markPaid($charge);
            }
            if ($charge->portal_link_id) {
                $tenant = DB::table('tenants')->where('id', $tenantId)->first();
                PortalPayments::apply($tenant, $charge);
            }
        });

        return response()->json(['message' => 'OK']);
    }

    /** Hasil akhir refund dari Xendit: cocokkan lewat ID refund atau ID pembayaran. */
    private function applyRefundCallback(string $tenantId, array $data): void
    {
        $status = strtoupper((string) ($data['status'] ?? ''));
        if (! in_array($status, ['SUCCEEDED', 'FAILED', 'CANCELLED'], true)) {
            return;
        }
        $charge = DB::table('payment_gateway_charges')->where('tenant_id', $tenantId)->whereNotNull('refund_status')
            ->where(fn ($q) => $q->where('provider_refund_id', (string) ($data['id'] ?? '_'))->orWhere('provider_payment_id', (string) ($data['payment_id'] ?? '_')))->first();
        if (! $charge) {
            return;
        }
        DB::table('payment_gateway_charges')->where('id', $charge->id)->update($status === 'SUCCEEDED'
            ? ['refund_status' => 'succeeded', 'refunded_at' => now(), 'refund_error' => null, 'updated_at' => now()]
            : ['refund_status' => 'failed', 'refund_error' => \Illuminate\Support\Str::limit('Refund gagal: '.($data['failure_code'] ?? $status), 190, ''), 'updated_at' => now()]);
    }
}
