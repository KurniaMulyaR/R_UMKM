<?php

namespace Tests\Feature;

use App\Support\AnomalyDetector;
use App\Support\PriceAdvisor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AnomalyAndPriceTest extends TestCase
{
    use RefreshDatabase;

    private string $variantId;

    private object $tenant;

    private string $outletId;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function prepare(float $price = 10000, float $cost = 6000, float $stock = 100): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 10:00', 'Asia/Jakarta'));
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Temuan', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ]);
        $this->post(route('products.store'), ['name' => 'Teh', 'unit_id' => DB::table('units')->value('id'), 'price' => $price, 'cost_price' => $cost, 'initial_stock' => $stock]);
        $this->variantId = (string) DB::table('product_variants')->value('id');
        $this->post(route('shifts.open'), ['opening_cash' => 0]);
        $this->tenant = DB::table('tenants')->first();
        $this->outletId = (string) DB::table('outlets')->value('id');
    }

    private function sell(int $quantity = 1): void
    {
        $unitPrice = (float) DB::table('product_prices')
            ->where('product_variant_id', $this->variantId)
            ->where('is_active', true)
            ->value('price');
        $total = $unitPrice * $quantity;

        $this->post(route('pos.checkout'), [
            'items' => [['variant_id' => $this->variantId, 'quantity' => $quantity]],
            'cash_received' => max(1000000, $total),
            'payments' => [['method' => 'cash', 'amount' => $total]],
        ])->assertSessionHasNoErrors();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function findings(array $thresholds = []): array
    {
        return AnomalyDetector::detect($this->tenant, $this->outletId, '2026-06-01', '2026-06-15', $thresholds);
    }

    private function ofType(string $type, array $thresholds = []): array
    {
        return array_values(array_filter($this->findings($thresholds), fn (array $f) => $f['type'] === $type));
    }

    public function test_clean_shop_has_no_findings(): void
    {
        $this->prepare();
        $this->sell(2);
        $this->assertSame([], $this->findings());
    }

    public function test_sale_below_cost_is_flagged_with_the_loss(): void
    {
        $this->prepare();
        DB::table('product_prices')->update(['price' => 5000]);
        $this->sell(3);

        $found = $this->ofType('jual_di_bawah_modal');
        $this->assertCount(1, $found);
        $this->assertSame('tinggi', $found[0]['severity']);
        $this->assertEquals(3000.0, $found[0]['amount']);
        $this->assertStringContainsString('Teh', $found[0]['title']);
    }

    public function test_large_discount_is_flagged_by_percent(): void
    {
        $this->prepare();
        $this->sell(1);
        DB::table('sales')->update(['subtotal' => 10000, 'discount_total' => 4000]);

        $found = $this->ofType('diskon_besar');
        $this->assertCount(1, $found);
        $this->assertEquals(4000.0, $found[0]['amount']);
        $this->assertStringContainsString('40%', $found[0]['detail']);
        $this->assertSame([], $this->ofType('diskon_besar', ['discount_percent' => 50]));
    }

    public function test_cashier_with_many_voids_is_flagged_but_not_a_normal_rate(): void
    {
        $this->prepare();
        foreach (range(1, 10) as $i) {
            $this->sell(1);
        }
        $this->assertSame([], $this->ofType('void_banyak'));

        $ownerSales = DB::table('sales')->where('cashier_user_id', auth()->id())->pluck('id')->all();
        $this->post(route('staff.store'), ['name' => 'Kasir pembanding', 'phone' => '081200000002', 'role' => 'cashier', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123'])->assertSessionHasNoErrors();
        $comparisonCashierId = DB::table('users')->where('phone', '081200000002')->value('id');
        foreach (range(1, 30) as $i) {
            $this->sell(1);
        }
        DB::table('sales')->where('cashier_user_id', auth()->id())->whereNotIn('id', $ownerSales)->update(['cashier_user_id' => $comparisonCashierId]);

        DB::table('sales')->whereIn('id', array_slice($ownerSales, 0, 4))->update(['status' => 'voided']);
        $found = $this->ofType('void_banyak');
        $this->assertCount(1, $found);
        $this->assertStringContainsString('4 dari 10', $found[0]['detail']);
    }

    public function test_cash_difference_over_threshold_is_flagged(): void
    {
        $this->prepare();
        $this->sell(1);
        DB::table('cash_shifts')->update(['status' => 'closed', 'closed_at' => '2026-06-15 20:00:00', 'expected_cash' => 110000, 'counted_cash' => 60000, 'cash_difference' => -50000]);
        $found = $this->ofType('selisih_kas');
        $this->assertCount(1, $found);
        $this->assertEquals(-50000.0, $found[0]['amount']);
        $this->assertSame([], $this->ofType('selisih_kas', ['cash_difference' => 60000]));
    }

    public function test_stock_loss_from_count_adjustment_is_flagged(): void
    {
        $this->prepare();
        $sourceId = (string) \Illuminate\Support\Str::uuid();
        DB::table('stock_movements')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'tenant_id' => $this->tenant->id, 'outlet_id' => $this->outletId, 'product_variant_id' => $this->variantId, 'occurred_at' => '2026-06-10 10:00:00',
            'movement_type' => 'count_adjustment', 'quantity_delta' => -30, 'unit_cost' => 6000, 'value_delta' => -180000, 'source_type' => 'test', 'source_id' => $sourceId, 'idempotency_key' => 'anomaly-test-1', 'created_at' => now(), 'updated_at' => now()]);

        $found = $this->ofType('kerugian_stok');
        $this->assertCount(1, $found);
        $this->assertEquals(180000.0, $found[0]['amount']);
    }

    public function test_price_suggestion_uses_latest_cost_and_rounds_up(): void
    {
        $this->prepare(10000, 6000);
        $supplier = $this->post(route('purchasing.suppliers.store'), ['name' => 'Agen']);
        $supplierId = (string) DB::table('suppliers')->value('id');
        $this->post(route('purchasing.store'), ['supplier_id' => $supplierId, 'items' => [['variant_id' => $this->variantId, 'quantity' => 10, 'unit_cost' => 9000]]])->assertSessionHasNoErrors();
        $this->sell(5);

        $result = PriceAdvisor::suggestions($this->tenant, $this->outletId, 20);
        $this->assertCount(1, $result['suggestions']);
        $row = $result['suggestions'][0];
        $this->assertEquals(9000.0, $row['cost']);
        $this->assertEquals(10.0, $row['margin_percent']);
        $this->assertEquals(11500.0, $row['suggested_price']);
        $this->assertEquals(5.0, $row['units_sold']);
        $this->assertEquals(7500.0, $row['extra_profit_if_same_volume']);
        $this->assertFalse($row['below_cost']);
        $this->assertSame([], PriceAdvisor::suggestions($this->tenant, $this->outletId, 5)['suggestions']);
    }

    public function test_missing_cost_is_reported_separately_and_rounding_steps(): void
    {
        $this->prepare(10000, 0);
        DB::table('stock_balances')->update(['average_cost' => 0]);
        $result = PriceAdvisor::suggestions($this->tenant, $this->outletId, 20);
        $this->assertSame([], $result['suggestions']);
        $this->assertCount(1, $result['missing_cost']);

        $this->assertEquals(1300.0, PriceAdvisor::roundUp(1234));
        $this->assertEquals(7500.0, PriceAdvisor::roundUp(7250));
        $this->assertEquals(64000.0, PriceAdvisor::roundUp(63400));
    }

    public function test_insights_page_renders_and_cashier_is_blocked(): void
    {
        $this->prepare();
        DB::table('product_prices')->update(['price' => 5000]);
        $this->sell(1);
        $this->get(route('ai.insights', ['from' => '2026-06-01', 'to' => '2026-06-15']))->assertOk()->assertSee('Dijual di bawah modal')->assertSee('Saran harga');

        $this->post(route('staff.store'), ['name' => 'Kasir', 'phone' => '081200000001', 'role' => 'cashier', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123'])->assertSessionHasNoErrors();
        $this->post('/logout');
        $this->post('/login', ['identity' => '081200000001', 'password' => 'rahasia123']);
        $this->get(route('ai.insights'))->assertForbidden();
    }
}
