<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PromoTest extends TestCase
{
    use RefreshDatabase;

    private string $variantId;

    private string $productId;

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Promo', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('products.store'), [
            'name' => 'Teh Botol', 'unit_id' => DB::table('units')->value('id'), 'price' => 10000, 'cost_price' => 6000, 'initial_stock' => 50,
        ])->assertRedirect(route('products.index'));
        $this->post(route('shifts.open'), ['opening_cash' => 100000])->assertRedirect(route('pos.index'));
        $this->variantId = (string) DB::table('product_variants')->value('id');
        $this->productId = (string) DB::table('products')->value('id');
    }

    private function promo(array $overrides): void
    {
        $this->post(route('promos.store'), $overrides + ['name' => 'Promo uji', 'type' => 'discount', 'scope_type' => 'all', 'discount_kind' => 'percent', 'discount_value' => 10])->assertSessionHasNoErrors();
    }

    private function checkout(int $quantity, float $amount, float $manualDiscount = 0)
    {
        return $this->postJson(route('pos.checkout'), [
            'client_transaction_id' => (string) Str::uuid(), 'discount' => $manualDiscount,
            'items' => [['variant_id' => $this->variantId, 'quantity' => $quantity]],
            'cash_received' => 500000, 'payments' => [['method' => 'cash', 'amount' => $amount]],
        ]);
    }

    public function test_percent_promo_reduces_total_and_is_recorded_per_line(): void
    {
        $this->prepare();
        $this->promo(['name' => 'Diskon 10%', 'scope_type' => 'product', 'scope_id' => $this->productId]);

        $this->checkout(2, 20000)->assertStatus(422);
        $this->checkout(2, 18000)->assertCreated();

        $sale = DB::table('sales')->first();
        $this->assertSame(18000.0, (float) $sale->grand_total);
        $this->assertSame(2000.0, (float) $sale->promo_total);
        $this->assertSame(2000.0, (float) $sale->discount_total);
        $item = DB::table('sale_items')->first();
        $this->assertSame(2000.0, (float) $item->promo_discount);
        $this->assertSame('Diskon 10%', $item->promo_name);
        $this->assertSame(18000.0, (float) $item->line_total);
        $this->assertEquals(DB::table('journal_lines')->sum('debit'), DB::table('journal_lines')->sum('credit'));
    }

    public function test_tier_price_applies_from_minimum_quantity(): void
    {
        $this->prepare();
        $this->promo(['name' => 'Grosir', 'type' => 'tier', 'tiers_text' => "3=9000\n10=8000"]);

        $this->checkout(2, 20000)->assertCreated();
        $this->checkout(3, 27000)->assertCreated();
        $this->checkout(10, 80000)->assertCreated();
        $this->assertSame([0.0, 3000.0, 20000.0], DB::table('sales')->orderBy('promo_total')->pluck('promo_total')->map(fn ($v) => (float) $v)->all());
    }

    public function test_buy_x_get_y_free_counts_free_units_and_keeps_stock_deduction(): void
    {
        $this->prepare();
        $this->promo(['name' => 'Beli 2 gratis 1', 'type' => 'bogo', 'buy_quantity' => 2, 'free_quantity' => 1]);

        $this->checkout(2, 20000)->assertCreated();
        $freeSale = $this->checkout(3, 20000)->assertCreated();
        $this->assertSame(10000.0, (float) DB::table('sales')->where('sale_number', $freeSale->json('receipt.sale_number'))->value('promo_total'));
        $this->assertSame(45.0, (float) DB::table('stock_balances')->where('product_variant_id', $this->variantId)->value('quantity_on_hand'));
    }

    public function test_non_stackable_promo_is_skipped_when_manual_discount_is_used(): void
    {
        $this->prepare();
        $this->promo(['name' => 'Tidak digabung']);

        $this->checkout(2, 19000, 1000)->assertCreated();
        $sale = DB::table('sales')->first();
        $this->assertSame(0.0, (float) $sale->promo_total);
        $this->assertSame(1000.0, (float) $sale->discount_total);

        $this->promo(['name' => 'Boleh digabung', 'discount_value' => 20, 'is_stackable' => 1]);
        $secondResponse = $this->checkout(2, 15000, 1000)->assertCreated();
        $second = DB::table('sales')->where('sale_number', $secondResponse->json('receipt.sale_number'))->first();
        $this->assertSame(4000.0, (float) $second->promo_total);
        $this->assertSame(5000.0, (float) $second->discount_total);
    }

    public function test_editing_a_sale_reapplies_its_active_promo_to_the_updated_quantity(): void
    {
        $this->prepare();
        $this->promo(['name' => 'Diskon 10%']);
        $this->checkout(2, 18000)->assertCreated();
        $sale = DB::table('sales')->first();
        $item = DB::table('sale_items')->where('sale_id', $sale->id)->first();

        $this->put(route('sales.replace', $sale->id), [
            'items' => [['sale_item_id' => $item->id, 'quantity' => 3]],
            'method' => 'cash', 'cash_received' => 27000,
        ])->assertSessionHasNoErrors();

        $replacement = DB::table('sales')->where('status', 'completed')->first();
        $this->assertSame('voided', DB::table('sales')->where('id', $sale->id)->value('status'));
        $this->assertSame(3000.0, (float) $replacement->promo_total);
        $this->assertSame(27000.0, (float) $replacement->grand_total);
        $this->assertSame(3000.0, (float) DB::table('sale_items')->where('sale_id', $replacement->id)->value('promo_discount'));
    }

    public function test_return_refund_is_proportional_to_the_price_after_promo(): void
    {
        $this->prepare();
        $this->promo(['name' => 'Diskon 10%']);
        $this->checkout(2, 18000)->assertCreated();
        $sale = DB::table('sales')->first();
        $item = DB::table('sale_items')->where('sale_id', $sale->id)->first();

        $this->post(route('sales.return.store', $sale->id), [
            'reason' => 'Satu barang dikembalikan', 'refund_method' => 'cash',
            'items' => [$item->id => ['quantity' => 1, 'condition' => 'good']],
        ])->assertSessionHasNoErrors();

        $return = DB::table('sale_returns')->where('sale_id', $sale->id)->first();
        $returnedItem = DB::table('sale_return_items')->where('sale_return_id', $return->id)->first();
        $this->assertSame(9000.0, (float) $return->refund_total);
        $this->assertSame(9000.0, (float) $returnedItem->refund_amount);
    }

    public function test_promo_is_applied_before_exclusive_ppn(): void
    {
        $this->prepare();
        DB::table('tenants')->update(['settings' => json_encode(['ppn_enabled' => true, 'ppn_rate' => 11, 'ppn_mode' => 'exclusive'])]);
        $this->promo(['name' => 'Diskon 10%']);

        $this->checkout(2, 19980)->assertCreated();

        $sale = DB::table('sales')->first();
        $this->assertSame(2000.0, (float) $sale->promo_total);
        $this->assertSame(1980.0, (float) $sale->tax_total);
        $this->assertSame(19980.0, (float) $sale->grand_total);
    }

    public function test_promo_is_applied_before_inclusive_ppn(): void
    {
        $this->prepare();
        DB::table('tenants')->update(['settings' => json_encode(['ppn_enabled' => true, 'ppn_rate' => 11, 'ppn_mode' => 'inclusive'])]);
        $this->promo(['name' => 'Diskon 10%']);

        $this->checkout(2, 18000)->assertCreated();

        $sale = DB::table('sales')->first();
        $item = DB::table('sale_items')->where('sale_id', $sale->id)->first();
        $this->assertSame(2000.0, (float) $sale->promo_total);
        $this->assertSame(1783.78, (float) $sale->tax_total);
        $this->assertSame(18000.0, (float) $sale->grand_total);
        $this->assertSame(16216.22, (float) $item->line_total);
    }

    public function test_expired_and_inactive_promos_do_not_apply(): void
    {
        $this->prepare();
        $this->promo(['name' => 'Kemarin', 'ends_on' => now('Asia/Jakarta')->subDay()->toDateString()]);
        $this->promo(['name' => 'Nanti', 'starts_on' => now('Asia/Jakarta')->addDay()->toDateString()]);
        $this->promo(['name' => 'Mati']);
        $dead = DB::table('promotions')->where('name', 'Mati')->value('id');
        $this->post(route('promos.toggle', $dead))->assertSessionHasNoErrors();

        $this->checkout(2, 20000)->assertCreated();
        $this->assertSame(0.0, (float) DB::table('sales')->value('promo_total'));
    }

    public function test_preview_matches_checkout_and_warns_below_cost(): void
    {
        $this->prepare();
        $this->promo(['name' => 'Diskon 10%']);

        $this->postJson(route('pos.promo-preview'), ['items' => [['variant_id' => $this->variantId, 'quantity' => 2, 'price' => 10000]]])
            ->assertOk()->assertJsonPath('total', 2000)->assertJsonPath("lines.{$this->variantId}.name", 'Diskon 10%');
        $this->postJson(route('pos.promo-preview'), ['items' => [['variant_id' => $this->variantId, 'quantity' => 2, 'price' => 10000]], 'has_manual_discount' => true])
            ->assertOk()->assertJsonPath('total', 0)->assertJsonPath('skipped.0', 'Diskon 10%');

        $response = $this->post(route('promos.store'), ['name' => 'Rugi', 'type' => 'discount', 'scope_type' => 'all', 'discount_kind' => 'percent', 'discount_value' => 50]);
        $this->assertStringContainsString('di bawah HPP', (string) session('success'));
    }

    public function test_promo_validation_and_audit(): void
    {
        $this->prepare();
        $this->post(route('promos.store'), ['name' => 'X', 'type' => 'tier', 'scope_type' => 'all', 'tiers_text' => 'asal'])->assertSessionHasErrors('tiers_text');
        $this->post(route('promos.store'), ['name' => 'X', 'type' => 'discount', 'scope_type' => 'product', 'discount_kind' => 'percent', 'discount_value' => 10])->assertSessionHasErrors('scope_id');
        $this->post(route('promos.store'), ['name' => 'X', 'type' => 'discount', 'scope_type' => 'all', 'discount_kind' => 'percent', 'discount_value' => 150])->assertSessionHasErrors('discount_value');

        $this->promo(['name' => 'Valid']);
        $this->assertTrue(DB::table('audit_logs')->where('action', 'promo.created')->exists());
        $this->get(route('promos.index'))->assertOk()->assertSee('Valid');
    }
}
