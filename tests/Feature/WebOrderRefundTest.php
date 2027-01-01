<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebOrderRefundTest extends TestCase
{
    use RefreshDatabase;

    private string $tenantId = '';

    private string $orderId = '';

    private string $chargeId = '';

    private function prepare(int $paidDaysAgo = 0, bool $withPaymentId = true): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Refund', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->tenantId = (string) DB::table('tenants')->value('id');
        $outletId = (string) DB::table('outlets')->value('id');
        DB::table('payment_gateway_settings')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'provider' => 'xendit', 'secret_key' => Crypt::encryptString('xnd_test'),
            'callback_token' => Crypt::encryptString('cb-secret'), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->orderId = (string) Str::uuid();
        $paidAt = now()->subDays($paidDaysAgo);
        DB::table('web_orders')->insert(array_merge((array) $this->orderBase(), ['id' => $this->orderId, 'tenant_id' => $this->tenantId, 'paid_at' => $paidAt]));
        $this->chargeId = (string) Str::uuid();
        DB::table('payment_gateway_charges')->insert(['id' => $this->chargeId, 'tenant_id' => $this->tenantId, 'outlet_id' => $outletId, 'provider' => 'xendit', 'reference_id' => 'rk-'.Str::uuid(), 'provider_payment_id' => $withPaymentId ? 'qrpy_123' : null,
            'amount' => 10000, 'status' => 'paid', 'paid_at' => $paidAt, 'web_order_id' => $this->orderId, 'payload' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function orderBase(): object
    {
        return (object) ['number' => 'WEB-TEST-1', 'customer_name' => 'Budi', 'customer_phone' => '081234560000', 'status' => 'confirmed', 'total' => 10000, 'submitter_hash' => str_repeat('a', 64), 'created_at' => now(), 'updated_at' => now()];
    }

    public function test_refund_calls_xendit_cancels_order_and_records_it(): void
    {
        $this->prepare();
        Http::fake(['api.xendit.co/*' => Http::response(['id' => 'qrfd_1', 'status' => 'PENDING'])]);
        $this->post(route('weborders.refund', $this->orderId))->assertSessionHasNoErrors()->assertSessionHas('success');
        Http::assertSent(fn ($request) => str_contains($request->url(), '/qr_codes/payments/qrpy_123/refunds'));
        $charge = DB::table('payment_gateway_charges')->first();
        $this->assertSame('pending', $charge->refund_status);
        $this->assertSame('qrfd_1', $charge->provider_refund_id);
        $this->assertSame('cancelled', DB::table('web_orders')->value('status'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'web_order.refunded')->count());
        $this->post(route('weborders.refund', $this->orderId))->assertSessionHasErrors('status');
    }

    public function test_failed_refund_keeps_order_open_and_shows_reason(): void
    {
        $this->prepare();
        Http::fake(['api.xendit.co/*' => Http::response(['message' => 'Issuer tidak mendukung refund'], 400)]);
        $this->post(route('weborders.refund', $this->orderId))->assertSessionHasErrors('status');
        $this->assertSame('confirmed', DB::table('web_orders')->value('status'));
        $this->assertNull(DB::table('payment_gateway_charges')->value('refund_status'));
        $this->assertNotNull(DB::table('payment_gateway_charges')->value('refund_error'));
    }

    public function test_manual_refund_marks_order_cancelled_without_calling_xendit(): void
    {
        $this->prepare();
        Http::fake();
        $this->post(route('weborders.refund.manual', $this->orderId))->assertSessionHasNoErrors();
        Http::assertNothingSent();
        $this->assertSame('manual', DB::table('payment_gateway_charges')->value('refund_status'));
        $this->assertSame('cancelled', DB::table('web_orders')->value('status'));
    }

    public function test_refund_is_refused_after_window_and_for_orders_already_turned_into_sales(): void
    {
        $this->prepare(9);
        Http::fake();
        $this->post(route('weborders.refund', $this->orderId))->assertSessionHasErrors('status');
        Http::assertNothingSent();
        DB::table('payment_gateway_charges')->update(['paid_at' => now()]);
        DB::table('web_orders')->update(['paid_at' => now(), 'status' => 'done']);
        $this->post(route('weborders.refund.manual', $this->orderId))->assertSessionHasErrors('status');
    }

    public function test_cancel_button_route_points_paid_orders_to_refund_and_callback_finalizes_status(): void
    {
        $this->prepare();
        Http::fake(['api.xendit.co/*' => Http::response(['id' => 'qrfd_9', 'status' => 'PENDING'])]);
        $this->put(route('weborders.update', $this->orderId), ['status' => 'cancelled'])->assertSessionHasErrors('status');
        $this->post(route('weborders.refund', $this->orderId))->assertSessionHasNoErrors();
        $bad = $this->postJson(route('webhooks.xendit', $this->tenantId), ['event' => 'refund.succeeded', 'data' => ['id' => 'qrfd_9', 'status' => 'SUCCEEDED']], ['x-callback-token' => 'salah']);
        $bad->assertStatus(401);
        $this->assertSame('pending', DB::table('payment_gateway_charges')->value('refund_status'));
        $this->postJson(route('webhooks.xendit', $this->tenantId), ['event' => 'refund.succeeded', 'data' => ['id' => 'qrfd_9', 'status' => 'SUCCEEDED']], ['x-callback-token' => 'cb-secret'])->assertOk();
        $charge = DB::table('payment_gateway_charges')->first();
        $this->assertSame('succeeded', $charge->refund_status);
        $this->assertNotNull($charge->refunded_at);
    }
}
