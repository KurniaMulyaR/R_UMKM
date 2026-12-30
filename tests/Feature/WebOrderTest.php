<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebOrderTest extends TestCase
{
    use RefreshDatabase;

    private string $teh = '';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function prepare(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-30 10:00', 'Asia/Jakarta'));
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Pesan', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $unit = DB::table('units')->value('id');
        $this->post(route('products.store'), ['name' => 'Teh Botol', 'unit_id' => $unit, 'price' => 5000, 'cost_price' => 3111, 'initial_stock' => 10])->assertRedirect(route('products.index'));
        $this->teh = (string) DB::table('products')->where('name', 'Teh Botol')->value('id');
        $this->put(route('catalog.settings.update'), ['slug' => 'warung-pesan', 'catalog_enabled' => 1, 'catalog_whatsapp' => '081234567890'])->assertSessionHasNoErrors();
        $this->post(route('catalog.settings.products'), ['visible' => [$this->teh]])->assertSessionHasNoErrors();
    }

    /** @param  array<string, mixed>  $extra */
    private function order(array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('catalog.order', 'warung-pesan'), array_merge(['name' => 'Budi', 'phone' => '0812-3456-7000', 'note' => 'Ambil jam 5', 'items' => [['id' => $this->teh, 'qty' => 2]]], $extra));
    }

    public function test_order_is_priced_on_server_and_numbered_per_day(): void
    {
        $this->prepare();
        $this->post('/logout');

        $this->order(['items' => [['id' => $this->teh, 'qty' => 2, 'price' => 1]]])->assertOk()->assertJson(['ok' => true, 'number' => 'WEB-261230-001', 'total' => 10000]);
        $this->order(['phone' => '08123456999'])->assertOk()->assertJson(['number' => 'WEB-261230-002']);

        $row = DB::table('web_orders')->where('number', 'WEB-261230-001')->first();
        $this->assertSame('6281234567000', $row->customer_phone);
        $this->assertSame('new', $row->status);
        $this->assertSame(10000, (int) $row->total);
        $item = DB::table('web_order_items')->where('web_order_id', $row->id)->first();
        $this->assertSame([5000, 2, 10000], [(int) $item->unit_price, (int) $item->quantity, (int) $item->line_total]);
        $this->assertStringContainsString('wa.me/6281234567890', (string) $this->order(['phone' => '08123450000'])->json('whatsapp'));
    }

    public function test_invalid_orders_are_rejected_without_saving(): void
    {
        $this->prepare();
        $this->post('/logout');

        $this->order(['items' => [['id' => (string) Str::uuid(), 'qty' => 1]]])->assertStatus(422)->assertJson(['ok' => false]);
        $this->order(['phone' => '123'])->assertStatus(422);
        $this->order(['name' => ''])->assertStatus(422);
        $this->order(['items' => []])->assertStatus(422);
        $this->order(['items' => [['id' => $this->teh, 'qty' => 500]]])->assertStatus(422);
        $this->order(['website' => 'http://spam'])->assertOk();
        $this->assertSame(0, DB::table('web_orders')->count());
    }

    public function test_open_order_limit_per_phone(): void
    {
        $this->prepare();
        $this->post('/logout');
        for ($i = 1; $i <= 5; $i++) {
            $this->order()->assertOk();
        }

        $this->order()->assertStatus(422);
        $this->order(['phone' => '08999999999'])->assertOk();
    }

    public function test_owner_follows_status_flow_and_cannot_skip_steps(): void
    {
        $this->prepare();
        $this->order()->assertOk();
        $id = (string) DB::table('web_orders')->value('id');

        $this->get(route('weborders.index'))->assertOk()->assertSee('WEB-261230-001')->assertSee('2 x Teh Botol')->assertSee('Budi');
        $this->put(route('weborders.update', $id), ['status' => 'done'])->assertSessionHasErrors('status');
        $this->put(route('weborders.update', $id), ['status' => 'confirmed', 'owner_note' => 'Stok ada'])->assertSessionHasNoErrors();
        $this->put(route('weborders.update', $id), ['status' => 'ready'])->assertSessionHasNoErrors();
        $this->put(route('weborders.update', $id), ['status' => 'done'])->assertSessionHasNoErrors();

        $row = DB::table('web_orders')->first();
        $this->assertSame('done', $row->status);
        $this->assertSame('Stok ada', $row->owner_note);
        $this->assertNotNull($row->confirmed_at);
        $this->assertNotNull($row->completed_at);
        $this->put(route('weborders.update', $id), ['status' => 'cancelled'])->assertSessionHasErrors('status');
        $this->put(route('weborders.update', (string) Str::uuid()), ['status' => 'confirmed'])->assertNotFound();
        $this->get(route('weborders.index', ['status' => 'active']))->assertOk()->assertDontSee('WEB-261230-001');
    }

    public function test_public_page_has_order_form(): void
    {
        $this->prepare();
        $this->get(route('catalog.public', 'warung-pesan'))->assertOk()->assertSee('Kirim pesanan')->assertSee('warung-pesan/pesan', false);
        $this->get(route('site.preview'))->assertOk()->assertDontSee('id="basket-send"', false);
    }

    public function test_confirmed_order_becomes_pos_sale_once_and_reuses_customer(): void
    {
        $this->prepare();
        $this->order()->assertOk();
        $id = (string) DB::table('web_orders')->value('id');

        $this->post(route('weborders.convert', $id), ['method' => 'bank_transfer'])->assertSessionHasErrors('status');
        $this->put(route('weborders.update', $id), ['status' => 'confirmed'])->assertSessionHasNoErrors();
        $this->post(route('weborders.convert', $id), ['method' => 'bank_transfer'])->assertSessionHasErrors('shift');
        $this->post(route('shifts.open'), ['opening_cash' => 100000])->assertRedirect(route('pos.index'));

        $this->post(route('weborders.convert', $id), ['method' => 'bank_transfer'])->assertSessionHasNoErrors();
        $this->post(route('weborders.convert', $id), ['method' => 'bank_transfer'])->assertSessionHasErrors('status');

        $order = DB::table('web_orders')->first();
        $this->assertSame('done', $order->status);
        $this->assertNotNull($order->sale_id);
        $sale = DB::table('sales')->where('id', $order->sale_id)->first();
        $this->assertSame(10000.0, (float) $sale->grand_total);
        $this->assertSame($order->customer_id, $sale->customer_id);
        $this->assertSame('Budi', DB::table('customers')->where('id', $order->customer_id)->value('name'));
        $this->assertSame(1, DB::table('sales')->count());
        $this->assertSame(8.0, (float) DB::table('stock_balances')->sum('quantity_on_hand'));
        $this->get(route('weborders.index', ['status' => 'done']))->assertOk()->assertSee('lihat transaksi');
    }

    public function test_owner_gets_whatsapp_template_for_new_web_order_and_sidebar_badge(): void
    {
        $this->prepare();
        $this->post(route('inbox.settings.save'), ['phone_number_id' => '1234567890', 'access_token' => 'TOKEN', 'app_secret' => 'sekret', 'is_active' => 1, 'open_time' => '08:00', 'close_time' => '17:00',
            'open_days' => [1, 2, 3, 4, 5, 6, 7], 'sla_minutes' => 15, 'owner_notify_enabled' => 1, 'owner_notify_phone' => '08111222333', 'owner_notify_template' => 'pesan_baru_masuk'])->assertSessionHasNoErrors();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.OUT1']]])]);
        $this->get(route('dashboard'))->assertDontSee('Pesanan toko online (', false);
        $this->post('/logout');

        $this->order()->assertOk();

        Http::assertSent(fn ($request) => $request['to'] === '628111222333' && $request['template']['name'] === 'pesan_baru_masuk'
            && str_contains($request['template']['components'][0]['parameters'][0]['text'], 'WEB-261230-001'));
        $this->post('/login', ['identity' => '081234567890', 'password' => 'rahasia123']);
        $this->get(route('dashboard'))->assertSee('Pesanan toko online (1)', false);
    }

    public function test_order_still_saved_when_owner_notification_fails(): void
    {
        $this->prepare();
        $this->post(route('inbox.settings.save'), ['phone_number_id' => '1234567890', 'access_token' => 'TOKEN', 'app_secret' => 'sekret', 'is_active' => 1, 'open_time' => '08:00', 'close_time' => '17:00',
            'open_days' => [1, 2, 3, 4, 5, 6, 7], 'sla_minutes' => 15, 'owner_notify_enabled' => 1, 'owner_notify_phone' => '08111222333', 'owner_notify_template' => 'pesan_baru_masuk']);
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => 'x'], 500)]);
        $this->post('/logout');

        $this->order()->assertOk()->assertJson(['ok' => true]);

        $this->assertSame(1, DB::table('web_orders')->count());
    }
}
