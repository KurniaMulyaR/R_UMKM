<?php

namespace Tests\Feature;

use App\Support\RestockAdvisor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RestockTest extends TestCase
{
    use RefreshDatabase;

    private string $variantId;

    private string $supplierId;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Teh: stok awal $stock, jual $sell hari ini, minimum $min. Produk baru dihitung minimal 7 hari pengamatan. */
    private function prepare(float $min = 0, float $stock = 10, float $sell = 4): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 10:00', 'Asia/Jakarta'));
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Restock', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ]);
        $this->post(route('products.store'), ['name' => 'Teh', 'unit_id' => DB::table('units')->value('id'), 'price' => 10000, 'cost_price' => 6000, 'initial_stock' => $stock]);
        $this->variantId = (string) DB::table('product_variants')->value('id');
        DB::table('products')->update(['min_stock' => $min]);
        $this->post(route('shifts.open'), ['opening_cash' => 0]);
        if ($sell > 0) {
            $paymentAmount = $sell * 10000;
            $this->post(route('pos.checkout'), ['items' => [['variant_id' => $this->variantId, 'quantity' => $sell]], 'cash_received' => $paymentAmount, 'payments' => [['method' => 'cash', 'amount' => $paymentAmount]]])->assertSessionHasNoErrors();
        }
        $this->post(route('purchasing.suppliers.store'), ['name' => 'Agen Teh', 'phone' => '081200000009'])->assertSessionHasNoErrors();
        $this->supplierId = (string) DB::table('suppliers')->value('id');
    }

    private function suggestions(int $cover = 14, int $lead = 3): array
    {
        $tenant = DB::table('tenants')->first();

        return RestockAdvisor::suggestions($tenant, (string) DB::table('outlets')->value('id'), $cover, $lead, 28);
    }

    public function test_item_above_reorder_point_is_not_suggested(): void
    {
        $this->prepare(0, 100, 4);
        $this->assertSame([], $this->suggestions());
    }

    public function test_low_stock_item_is_suggested_up_to_the_cover_target(): void
    {
        $this->prepare(5, 10, 4);
        $rows = $this->suggestions();
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame($this->variantId, $row['variant_id']);
        $this->assertEquals(6.0, $row['on_hand']);
        // rata-rata 4 / 7 hari (produk baru, minimal 7 hari pengamatan)
        $rate = 4 / 7;
        $this->assertEqualsWithDelta($rate, $row['daily_rate'], 0.001);
        $target = max($rate * 17, 5) + 5;
        $this->assertEquals((float) ceil($target - 6), $row['quantity']);
        $this->assertEquals(6000.0, $row['unit_cost']);
        $this->assertNull($row['supplier_id']);
    }

    public function test_open_purchase_order_counts_as_incoming_stock(): void
    {
        $this->prepare(5, 10, 4);
        $this->assertCount(1, $this->suggestions());
        $this->post(route('purchasing.store'), ['supplier_id' => $this->supplierId, 'items' => [['variant_id' => $this->variantId, 'quantity' => 50, 'unit_cost' => 6500]]])->assertSessionHasNoErrors();

        $this->assertSame([], $this->suggestions());
    }

    public function test_last_purchase_supplies_supplier_and_cost(): void
    {
        $this->prepare(5, 10, 4);
        $this->post(route('purchasing.store'), ['supplier_id' => $this->supplierId, 'items' => [['variant_id' => $this->variantId, 'quantity' => 1, 'unit_cost' => 6500]]])->assertSessionHasNoErrors();
        DB::table('purchase_order_items')->update(['received_quantity' => 1]);
        DB::table('purchase_orders')->update(['status' => 'received']);

        $row = $this->suggestions()[0];
        $this->assertSame($this->supplierId, $row['supplier_id']);
        $this->assertEquals(6500.0, $row['unit_cost']);
    }

    public function test_draft_orders_are_created_per_supplier_and_stay_drafts(): void
    {
        $this->prepare(5, 10, 4);
        $row = $this->suggestions()[0];

        $this->get(route('purchasing.restock'))->assertOk()->assertSee('Teh');
        $this->post(route('purchasing.restock.draft'), ['lead' => 3, 'items' => [['variant_id' => $this->variantId, 'include' => 1, 'quantity' => $row['quantity'], 'unit_cost' => 6000, 'supplier_id' => $this->supplierId]]])
            ->assertRedirect(route('purchasing.index'))->assertSessionHasNoErrors();

        $order = DB::table('purchase_orders')->first();
        $this->assertSame('draft', $order->status);
        $this->assertSame($this->supplierId, $order->supplier_id);
        $this->assertSame('2026-06-18', (string) $order->needed_at);
        $item = DB::table('purchase_order_items')->first();
        $this->assertEquals($row['quantity'], (float) $item->ordered_quantity);
        $this->assertEquals(6000.0, (float) $item->unit_cost);
        $this->assertEquals(0.0, (float) DB::table('stock_balances')->where('product_variant_id', $this->variantId)->value('quantity_on_hand') - 6.0);
        $this->assertSame(1, DB::table('purchase_orders')->count());
    }

    public function test_draft_requires_a_selection_and_a_supplier(): void
    {
        $this->prepare(5, 10, 4);
        $item = ['variant_id' => $this->variantId, 'quantity' => 5, 'unit_cost' => 6000];

        $this->post(route('purchasing.restock.draft'), ['items' => [$item + ['supplier_id' => $this->supplierId]]])->assertSessionHasErrors('items');
        $this->post(route('purchasing.restock.draft'), ['items' => [$item + ['include' => 1]]])->assertSessionHasErrors('items');
        $this->assertSame(0, DB::table('purchase_orders')->count());
    }

    public function test_primary_supplier_overrides_last_purchase_supplier(): void
    {
        $this->prepare(5, 10, 4);
        $this->post(route('purchasing.store'), ['supplier_id' => $this->supplierId, 'items' => [['variant_id' => $this->variantId, 'quantity' => 1, 'unit_cost' => 6500]]])->assertSessionHasNoErrors();
        DB::table('purchase_orders')->update(['status' => 'received']);
        $this->post(route('purchasing.suppliers.store'), ['name' => 'Grosir Utama', 'phone' => '081200000010'])->assertSessionHasNoErrors();
        $primaryId = (string) DB::table('suppliers')->where('name', 'Grosir Utama')->value('id');
        DB::table('products')->update(['primary_supplier_id' => $primaryId]);

        $row = $this->suggestions()[0];
        $this->assertSame($primaryId, $row['supplier_id']);
        $this->assertTrue($row['primary_supplier']);
        $this->assertEquals(6000.0, $row['unit_cost']);
    }

    public function test_quantity_is_rounded_up_to_the_pack_size(): void
    {
        $this->prepare(5, 10, 4);
        $this->assertEquals(9.0, $this->suggestions()[0]['quantity']);
        DB::table('products')->update(['purchase_pack_size' => 12]);

        $row = $this->suggestions()[0];
        $this->assertEquals(12.0, $row['quantity']);
        $this->assertEquals(12.0, $row['pack_size']);
        $this->assertEquals(72000.0, $row['line_total']);
    }

    public function test_product_edit_saves_primary_supplier_and_pack_size_and_rejects_foreign_suppliers(): void
    {
        $this->prepare(5, 10, 4);
        $product = DB::table('products')->first();
        $base = ['name' => 'Teh', 'sku' => $product->sku, 'unit_id' => $product->base_unit_id, 'price' => 10000, 'cost_price' => 6000, 'min_stock' => 5, 'track_stock' => 1];

        $this->put(route('products.update', $product->id), $base + ['primary_supplier_id' => $this->supplierId, 'purchase_pack_size' => 24])->assertSessionHasNoErrors();
        $this->assertSame($this->supplierId, DB::table('products')->value('primary_supplier_id'));
        $this->assertEquals(24.0, (float) DB::table('products')->value('purchase_pack_size'));

        $this->put(route('products.update', $product->id), $base)->assertSessionHasNoErrors();
        $this->assertSame($this->supplierId, DB::table('products')->value('primary_supplier_id'));

        $this->put(route('products.update', $product->id), $base + ['primary_supplier_id' => (string) \Illuminate\Support\Str::uuid(), 'purchase_pack_size' => 24])->assertSessionHasErrors('primary_supplier_id');
    }

    public function test_seasonal_factor_math_is_clamped_and_needs_evidence(): void
    {
        $this->assertEquals(1.0, RestockAdvisor::seasonalFactor(100, 4, 17, 28));
        $this->assertEquals(1.65, RestockAdvisor::seasonalFactor(100, 100, 17, 28));
        $this->assertEquals(3.0, RestockAdvisor::seasonalFactor(1000, 100, 17, 28));
        $this->assertEquals(0.5, RestockAdvisor::seasonalFactor(10, 100, 17, 28));
    }

    public function test_last_years_sales_raise_the_recommendation_when_seasonal_is_on(): void
    {
        Carbon::setTestNow(Carbon::parse('2025-06-01 10:00', 'Asia/Jakarta'));
        $this->post('/setup', ['owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Musim', 'business_type' => 'grocery', 'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123']);
        $this->post(route('products.store'), ['name' => 'Teh', 'unit_id' => DB::table('units')->value('id'), 'price' => 10000, 'cost_price' => 6000, 'initial_stock' => 1000]);
        $variantId = (string) DB::table('product_variants')->value('id');
        $this->post(route('shifts.open'), ['opening_cash' => 0]);
        $sell = fn (int $qty) => $this->post(route('pos.checkout'), ['items' => [['variant_id' => $variantId, 'quantity' => $qty]], 'cash_received' => $qty * 10000, 'payments' => [['method' => 'cash', 'amount' => $qty * 10000]]])->assertSessionHasNoErrors();
        $sell(10);
        Carbon::setTestNow(Carbon::parse('2025-06-16 10:00', 'Asia/Jakarta'));
        $sell(20);
        Carbon::setTestNow(Carbon::parse('2026-06-15 10:00', 'Asia/Jakarta'));
        $sell(280);
        DB::table('stock_balances')->update(['quantity_on_hand' => 20]);

        $tenant = DB::table('tenants')->first();
        $outletId = (string) DB::table('outlets')->value('id');
        $on = RestockAdvisor::suggestions($tenant, $outletId, 14, 3, 28, true);
        $off = RestockAdvisor::suggestions($tenant, $outletId, 14, 3, 28, false);

        $this->assertEquals(3.0, $on[0]['season_factor']);
        $this->assertEquals(1.0, $off[0]['season_factor']);
        $this->assertGreaterThan($off[0]['quantity'], $on[0]['quantity']);
    }

    public function test_whatsapp_opens_a_prefilled_chat_for_approved_orders_only(): void
    {
        $this->prepare(5, 10, 4);
        $this->post(route('purchasing.store'), ['supplier_id' => $this->supplierId, 'needed_at' => '2026-06-20', 'items' => [['variant_id' => $this->variantId, 'quantity' => 9, 'unit_cost' => 6000]]])->assertSessionHasNoErrors();
        $orderId = (string) DB::table('purchase_orders')->value('id');

        $this->post(route('purchasing.whatsapp', $orderId))->assertStatus(422);

        $this->post(route('purchasing.approve', $orderId))->assertSessionHasNoErrors();
        $response = $this->post(route('purchasing.whatsapp', $orderId));
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://wa.me/6281200000009?text=', $location);
        $text = urldecode(substr($location, strlen('https://wa.me/6281200000009?text=')));
        $this->assertStringContainsString(DB::table('purchase_orders')->value('po_number'), $text);
        $this->assertStringContainsString('Teh', $text);
        $this->assertStringContainsString('Rp 54.000', $text);
        $this->assertStringContainsString('20/06/2026', $text);
        $this->assertNotNull(DB::table('purchase_orders')->value('whatsapp_opened_at'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'purchase_order.whatsapp_opened')->count());
    }

    public function test_whatsapp_needs_a_supplier_phone(): void
    {
        $this->prepare(5, 10, 4);
        DB::table('suppliers')->update(['phone' => null]);
        $this->post(route('purchasing.store'), ['supplier_id' => $this->supplierId, 'items' => [['variant_id' => $this->variantId, 'quantity' => 9, 'unit_cost' => 6000]]])->assertSessionHasNoErrors();
        $orderId = (string) DB::table('purchase_orders')->value('id');
        $this->post(route('purchasing.approve', $orderId));

        $this->post(route('purchasing.whatsapp', $orderId))->assertSessionHasErrors('phone');
        $this->assertNull(DB::table('purchase_orders')->value('whatsapp_opened_at'));
    }

    public function test_cheaper_supplier_is_suggested_but_not_switched(): void
    {
        $this->prepare(5, 10, 4);
        $this->post(route('purchasing.suppliers.store'), ['name' => 'Grosir Murah', 'phone' => '081200000011'])->assertSessionHasNoErrors();
        $cheapId = (string) DB::table('suppliers')->where('name', 'Grosir Murah')->value('id');
        $this->post(route('purchasing.store'), ['supplier_id' => $cheapId, 'items' => [['variant_id' => $this->variantId, 'quantity' => 1, 'unit_cost' => 5800]]])->assertSessionHasNoErrors();
        $this->post(route('purchasing.store'), ['supplier_id' => $this->supplierId, 'items' => [['variant_id' => $this->variantId, 'quantity' => 1, 'unit_cost' => 6500]]])->assertSessionHasNoErrors();
        DB::table('purchase_orders')->update(['status' => 'received']);
        DB::table('products')->update(['primary_supplier_id' => $this->supplierId]);

        $row = $this->suggestions()[0];

        $this->assertSame($this->supplierId, $row['supplier_id']);
        $this->assertEquals(6500.0, $row['unit_cost']);
        $this->assertCount(2, $row['offers']);
        $this->assertSame($cheapId, $row['cheaper']['supplier_id']);
        $this->assertEquals(10.8, $row['cheaper']['saving_percent']);
    }

    public function test_draft_purchase_orders_do_not_set_last_price_or_supplier(): void
    {
        $this->prepare(8, 10, 4);
        $this->post(route('purchasing.store'), ['supplier_id' => $this->supplierId, 'items' => [['variant_id' => $this->variantId, 'quantity' => 1, 'unit_cost' => 9999]]])->assertSessionHasNoErrors();
        DB::table('purchase_orders')->update(['status' => 'cancelled']);
        $this->post(route('purchasing.store'), ['supplier_id' => $this->supplierId, 'items' => [['variant_id' => $this->variantId, 'quantity' => 1, 'unit_cost' => 7777]]])->assertSessionHasNoErrors();

        $row = $this->suggestions()[0];

        $this->assertNull($row['supplier_id']);
        $this->assertEquals(6000.0, $row['unit_cost']);
        $this->assertSame([], $row['offers']);
    }

    public function test_cheaper_offer_needs_three_percent_saving(): void
    {
        $offers = [['supplier_id' => 'b', 'supplier_name' => 'B', 'unit_cost' => 98.0], ['supplier_id' => 'a', 'supplier_name' => 'A', 'unit_cost' => 100.0]];
        $this->assertNull(RestockAdvisor::cheaperOffer($offers, 'a', 100.0));
        $this->assertSame('b', RestockAdvisor::cheaperOffer([['supplier_id' => 'b', 'supplier_name' => 'B', 'unit_cost' => 90.0]], 'a', 100.0)['supplier_id']);
        $this->assertNull(RestockAdvisor::cheaperOffer([['supplier_id' => 'a', 'supplier_name' => 'A', 'unit_cost' => 50.0]], 'a', 100.0));
    }

    public function test_po_form_carries_last_cost_per_supplier(): void
    {
        $this->prepare(5, 10, 4);
        $this->post(route('purchasing.store'), ['supplier_id' => $this->supplierId, 'items' => [['variant_id' => $this->variantId, 'quantity' => 1, 'unit_cost' => 6500]]])->assertSessionHasNoErrors();
        $this->get(route('purchasing.create'))->assertOk()->assertDontSee('"'.$this->variantId.'":6500', false);
        DB::table('purchase_orders')->update(['status' => 'ordered']);

        $this->get(route('purchasing.create'))->assertOk()->assertSee('"'.$this->supplierId.'":{"'.$this->variantId.'":6500', false);
    }

    public function test_cashier_cannot_use_restock(): void
    {
        $this->prepare(5, 10, 4);
        $this->post(route('staff.store'), ['name' => 'Kasir', 'phone' => '081200000001', 'role' => 'cashier', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123'])->assertSessionHasNoErrors();
        $this->post('/logout');
        $this->post('/login', ['identity' => '081200000001', 'password' => 'rahasia123']);

        $this->get(route('purchasing.restock'))->assertForbidden();
        $this->post(route('purchasing.restock.draft'), ['items' => []])->assertForbidden();
    }
}
