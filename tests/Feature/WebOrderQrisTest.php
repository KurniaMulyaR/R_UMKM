<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebOrderQrisTest extends TestCase
{
    use RefreshDatabase;

    private string $teh = '';

    private string $tenantId = '';

    private function prepare(bool $gateway = true): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Qris', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $unit = DB::table('units')->value('id');
        $this->post(route('products.store'), ['name' => 'Teh Botol', 'unit_id' => $unit, 'price' => 5000, 'cost_price' => 3111, 'initial_stock' => 10])->assertRedirect(route('products.index'));
        $this->teh = (string) DB::table('products')->where('name', 'Teh Botol')->value('id');
        $this->put(route('catalog.settings.update'), ['slug' => 'warung-qris', 'catalog_enabled' => 1, 'catalog_whatsapp' => '081234567890'])->assertSessionHasNoErrors();
        $this->post(route('catalog.settings.products'), ['visible' => [$this->teh]])->assertSessionHasNoErrors();
        $this->tenantId = (string) DB::table('tenants')->value('id');
        if ($gateway) {
            DB::table('payment_gateway_settings')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenantId, 'provider' => 'xendit', 'secret_key' => Crypt::encryptString('xnd_test'),
                'callback_token' => Crypt::encryptString('cb-secret'), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        Http::fake(['api.xendit.co/*' => Http::response(['id' => 'qr_1', 'qr_string' => '000201QRIS', 'expires_at' => now()->addMinutes(30)->toIso8601String()])]);
        $this->post('/logout');
    }

    /** @return array{0: string, 1: string} */
    private function placeOrder(): array
    {
        $response = $this->postJson(route('catalog.order', 'warung-qris'), ['name' => 'Budi', 'phone' => '081234560000', 'items' => [['id' => $this->teh, 'qty' => 2]]])->assertOk();
        $url = (string) $response->json('track_url');
        $this->assertStringContainsString('/toko/warung-qris/pesanan/', $url);

        return [$url, substr($url, -40)];
    }

    private function webhook(string $reference, float $amount, string $token = 'cb-secret')
    {
        return $this->postJson(route('webhooks.xendit', $this->tenantId), ['data' => ['reference_id' => $reference, 'status' => 'SUCCEEDED', 'amount' => $amount, 'id' => 'pay_1']], ['x-callback-token' => $token]);
    }

    public function test_order_page_is_private_noindex_and_offers_qris_only_with_gateway(): void
    {
        $this->prepare();
        [$url, $token] = $this->placeOrder();

        $this->get($url)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Referrer-Policy', 'no-referrer')->assertSee('2 x Teh Botol')->assertSee('dengan QRIS');
        $this->get(route('order.show', ['warung-qris', str_repeat('a', 40)]))->assertNotFound();
        $this->get(route('order.show', ['warung-qris', 'pendek']))->assertNotFound();

        DB::table('payment_gateway_settings')->delete();
        $this->get($url)->assertOk()->assertDontSee('dengan QRIS')->assertSee('langsung ke toko');
        $this->assertSame(40, strlen($token));
    }

    public function test_qris_charge_is_created_once_while_pending_and_paid_by_webhook(): void
    {
        $this->prepare();
        [, $token] = $this->placeOrder();

        $first = $this->postJson(route('order.qris', ['warung-qris', $token]))->assertOk()->assertJson(['qr_string' => '000201QRIS', 'amount' => 10000]);
        $this->postJson(route('order.qris', ['warung-qris', $token]))->assertOk()->assertJson(['id' => $first->json('id')]);
        $this->assertSame(1, DB::table('payment_gateway_charges')->count());
        $this->getJson($first->json('status_url'))->assertOk()->assertJson(['status' => 'pending']);

        $reference = (string) DB::table('payment_gateway_charges')->value('reference_id');
        $this->webhook($reference, 5000)->assertOk();
        $this->assertNull(DB::table('web_orders')->value('paid_at'));
        $this->webhook($reference, 10000, 'salah')->assertStatus(401);
        $this->webhook($reference, 10000)->assertOk();

        $order = DB::table('web_orders')->first();
        $this->assertNotNull($order->paid_at);
        $this->assertSame(10000, (int) $order->paid_amount);
        $this->getJson($first->json('status_url'))->assertOk()->assertJson(['status' => 'paid']);
        $this->postJson(route('order.qris', ['warung-qris', $token]))->assertStatus(422);
    }

    public function test_qris_is_refused_without_gateway_and_for_unknown_or_foreign_tokens(): void
    {
        $this->prepare(false);
        [, $token] = $this->placeOrder();

        $this->postJson(route('order.qris', ['warung-qris', $token]))->assertStatus(422);
        $this->postJson(route('order.qris', ['warung-qris', str_repeat('b', 40)]))->assertNotFound();
        $this->getJson(route('order.qris.status', ['warung-qris', $token, (string) Str::uuid()]))->assertNotFound();
        $this->assertSame(0, DB::table('payment_gateway_charges')->count());
    }

    public function test_paid_order_converts_as_qris_sale_marks_charge_used_and_cannot_be_cancelled(): void
    {
        $this->prepare();
        [, $token] = $this->placeOrder();
        $this->postJson(route('order.qris', ['warung-qris', $token]))->assertOk();
        $this->webhook((string) DB::table('payment_gateway_charges')->value('reference_id'), 10000)->assertOk();
        $this->post('/login', ['identity' => '081234567890', 'password' => 'rahasia123']);
        $id = (string) DB::table('web_orders')->value('id');

        $this->get(route('weborders.index'))->assertOk()->assertSee('Lunas QRIS');
        $this->put(route('weborders.update', $id), ['status' => 'confirmed'])->assertSessionHasNoErrors();
        $this->put(route('weborders.update', $id), ['status' => 'cancelled'])->assertSessionHasErrors('status');
        $this->post(route('shifts.open'), ['opening_cash' => 100000])->assertRedirect(route('pos.index'));
        $this->post(route('weborders.convert', $id), ['method' => 'cash'])->assertSessionHasNoErrors();

        $order = DB::table('web_orders')->first();
        $this->assertSame('done', $order->status);
        $this->assertSame(['qris_external'], DB::table('payments')->pluck('method')->all());
        $charge = DB::table('payment_gateway_charges')->first();
        $this->assertSame('used', $charge->status);
        $this->assertSame($order->sale_id, $charge->sale_id);
    }

    public function test_block_order_page_has_drag_handles_and_email_addon_requires_own_domain(): void
    {
        $this->prepare(false);
        $this->post('/login', ['identity' => '081234567890', 'password' => 'rahasia123']);

        $this->get(route('site.edit'))->assertOk()->assertSee('data-block-row', false)->assertSee('Seret baris untuk mengubah urutan');
        $this->get(route('site.services'))->assertOk()->assertSee('Tambahkan atau beli domain dulu');
        $this->post(route('site.services.request'), ['type' => 'email_addon', 'domain_id' => (string) Str::uuid(), 'mailboxes' => 'info'])->assertSessionHasErrors('domain_id');

        $domainId = (string) Str::uuid();
        DB::table('custom_domains')->insert(['id' => $domainId, 'tenant_id' => $this->tenantId, 'domain' => 'tokoku.test', 'verify_token' => 'tok', 'created_at' => now(), 'updated_at' => now()]);
        $this->get(route('site.services'))->assertSee('Minta penawaran email');
        $this->post(route('site.services.request'), ['type' => 'email_addon', 'domain_id' => $domainId, 'mailboxes' => '<b>info</b>, admin'])->assertSessionHasNoErrors();

        $payload = json_decode((string) DB::table('site_service_requests')->where('type', 'email_addon')->value('payload'), true);
        $this->assertSame(['domain' => 'tokoku.test', 'mailboxes' => 'info, admin'], $payload);
    }
}
