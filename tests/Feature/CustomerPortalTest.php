<?php

namespace Tests\Feature;

use App\Support\PortalLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CustomerPortalTest extends TestCase
{
    use RefreshDatabase;

    private string $saleId;
    private string $tenantId;

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Portal', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->tenantId = (string) DB::table('tenants')->value('id');
        $this->post(route('products.store'), ['name' => 'Beras', 'sku' => 'BERAS', 'unit_id' => DB::table('units')->value('id'), 'price' => 100000, 'cost_price' => 60000, 'initial_stock' => 20])->assertRedirect(route('products.index'));
        $variantId = (string) DB::table('product_variants')->where('sku', 'BERAS')->value('id');
        $this->post(route('customers.store'), ['name' => 'Bu Sari']);
        $customerId = (string) DB::table('customers')->value('id');
        $this->post(route('shifts.open'), ['opening_cash' => 100000])->assertRedirect(route('pos.index'));
        $this->post(route('pos.checkout'), [
            'customer_id' => $customerId, 'items' => [['variant_id' => $variantId, 'quantity' => 2]],
            'payments' => [['method' => 'credit', 'amount' => 200000]],
        ])->assertSessionHasNoErrors();
        $this->saleId = (string) DB::table('sales')->value('id');
    }

    private function enableGateway(): void
    {
        DB::table('payment_gateway_settings')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'tenant_id' => $this->tenantId, 'provider' => 'xendit',
            'secret_key' => Crypt::encryptString('xnd_test'), 'callback_token' => Crypt::encryptString('cb-secret'), 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Http::fake(['api.xendit.co/*' => Http::response(['id' => 'qr_1', 'qr_string' => '000201QRIS', 'expires_at' => now()->addMinutes(15)->toIso8601String()])]);
    }

    private function link(): string
    {
        $this->post(route('sales.portal-link.store', $this->saleId))->assertSessionHasNoErrors();
        $link = DB::table('customer_portal_links')->first();

        return Crypt::decryptString($link->token_encrypted);
    }

    private function webhook(string $reference, float $amount, string $token = 'cb-secret')
    {
        return $this->postJson(route('webhooks.xendit', $this->tenantId), ['data' => ['reference_id' => $reference, 'status' => 'SUCCEEDED', 'amount' => $amount, 'id' => 'pay_1']], ['x-callback-token' => $token]);
    }

    public function test_portal_shows_only_that_invoice_without_login(): void
    {
        $this->prepare();
        $token = $this->link();
        auth()->logout();
        $this->flushSession();

        $this->get(route('portal.show', $token))->assertOk()->assertSee('Rp 200.000')->assertSee('Beras')->assertDontSee('Bu Sari@');
        $this->assertSame(1, (int) DB::table('customer_portal_links')->value('view_count'));
        $this->get(route('portal.show', str_repeat('a', 48)))->assertNotFound();
        $this->assertNotSame($token, DB::table('customer_portal_links')->value('token_hash'));
    }

    public function test_revoked_and_expired_links_are_rejected_immediately(): void
    {
        $this->prepare();
        $token = $this->link();
        $this->get(route('portal.show', $token))->assertOk();

        $this->delete(route('sales.portal-link.revoke', $this->saleId))->assertSessionHasNoErrors();
        $this->get(route('portal.show', $token))->assertNotFound();

        $fresh = $this->link();
        DB::table('customer_portal_links')->where('token_hash', PortalLinks::hash($fresh))->update(['expires_at' => now()->subMinute()]);
        $this->get(route('portal.show', $fresh))->assertNotFound();
    }

    public function test_link_requires_a_customer_sale(): void
    {
        $this->prepare();
        DB::table('sales')->where('id', $this->saleId)->update(['customer_id' => null]);
        $this->post(route('sales.portal-link.store', $this->saleId))->assertNotFound();
    }

    public function test_online_payment_reduces_receivable_once_even_if_webhook_repeats(): void
    {
        $this->prepare();
        $this->enableGateway();
        $token = $this->link();

        $charge = $this->postJson(route('portal.charge', $token), ['amount' => 150000])->assertOk()->json();
        $reference = (string) DB::table('payment_gateway_charges')->value('reference_id');
        $this->getJson($charge['status_url'])->assertJson(['status' => 'pending']);

        $this->webhook($reference, 150000)->assertOk();
        $this->webhook($reference, 150000)->assertOk();

        $this->assertSame(150000.0, (float) DB::table('sales')->where('id', $this->saleId)->value('paid_total'));
        $this->assertSame(1, DB::table('payments')->where('provider', 'xendit')->count());
        $portalPaymentId = DB::table('payments')->where('provider', 'xendit')->value('id');
        $this->assertSame(2, DB::table('payment_allocations')->where('sale_id', $this->saleId)->count());
        $this->assertSame(1, DB::table('payment_allocations')->where('sale_id', $this->saleId)->where('payment_id', $portalPaymentId)->count());
        $this->assertSame(1, DB::table('journal_entries')->where('description', 'like', 'Pembayaran portal%')->count());
        $this->getJson($charge['status_url'])->assertJson(['status' => 'paid']);
        $this->get(route('portal.show', $token))->assertSee('Rp 50.000');

        $debit = (float) DB::table('journal_lines')->sum('debit');
        $credit = (float) DB::table('journal_lines')->sum('credit');
        $this->assertEqualsWithDelta($debit, $credit, 0.01);
    }

    public function test_webhook_with_wrong_token_does_not_apply_payment(): void
    {
        $this->prepare();
        $this->enableGateway();
        $token = $this->link();
        $this->postJson(route('portal.charge', $token))->assertOk();
        $reference = (string) DB::table('payment_gateway_charges')->value('reference_id');

        $this->webhook($reference, 200000, 'salah')->assertStatus(401);
        $this->assertSame(0.0, (float) DB::table('sales')->where('id', $this->saleId)->value('paid_total'));
    }

    public function test_payment_exceeding_remaining_balance_goes_to_review(): void
    {
        $this->prepare();
        $this->enableGateway();
        $token = $this->link();
        $this->postJson(route('portal.charge', $token), ['amount' => 200000])->assertOk();
        $reference = (string) DB::table('payment_gateway_charges')->value('reference_id');
        DB::table('sales')->where('id', $this->saleId)->update(['paid_total' => 100000]);

        $this->webhook($reference, 200000)->assertOk();

        $this->assertSame('needs_review', DB::table('payment_gateway_charges')->value('status'));
        $this->assertSame(100000.0, (float) DB::table('sales')->where('id', $this->saleId)->value('paid_total'));
        $this->assertSame(0, DB::table('payments')->where('provider', 'xendit')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'sale.portal_payment_review')->count());
    }

    public function test_charge_rejects_amount_above_balance_and_missing_gateway(): void
    {
        $this->prepare();
        $token = $this->link();
        $this->postJson(route('portal.charge', $token))->assertStatus(422);

        $this->enableGateway();
        $this->postJson(route('portal.charge', $token), ['amount' => 999999])->assertStatus(422);
        $this->assertSame(0, DB::table('payment_gateway_charges')->count());
    }

    public function test_portal_charge_never_appears_in_pos_paid_charges(): void
    {
        $this->prepare();
        $this->enableGateway();
        $token = $this->link();
        $this->postJson(route('portal.charge', $token))->assertOk();
        $this->assertNull(DB::table('payment_gateway_charges')->value('cashier_user_id'));
    }
}
