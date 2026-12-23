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
            $this->post(route('pos.checkout'), ['items' => [['variant_id' => $this->variantId, 'quantity' => $sell]], 'cash_received' => 100000, 'payments' => [['method' => 'cash', 'amount' => 100000]]])->assertSessionHasNoErrors();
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
