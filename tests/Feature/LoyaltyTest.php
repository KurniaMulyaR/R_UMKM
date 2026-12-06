<?php

namespace Tests\Feature;

use App\Support\LoyaltyEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class LoyaltyTest extends TestCase
{
    use RefreshDatabase;

    private string $variantId;

    private string $customerId;

    private function prepare(bool $enabled = true): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Loyal', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('products.store'), [
            'name' => 'Teh Botol', 'unit_id' => DB::table('units')->value('id'), 'price' => 10000, 'cost_price' => 6000, 'initial_stock' => 100,
        ])->assertRedirect(route('products.index'));
        $this->post(route('shifts.open'), ['opening_cash' => 100000])->assertRedirect(route('pos.index'));
        $this->variantId = (string) DB::table('product_variants')->value('id');
        $this->customerId = (string) Str::uuid();
        DB::table('customers')->insert(['id' => $this->customerId, 'tenant_id' => DB::table('tenants')->value('id'), 'name' => 'Budi', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->put(route('loyalty.settings'), [
            'enabled' => $enabled ? 1 : 0, 'earn_per' => 1000, 'redeem_value' => 100, 'min_redeem' => 10, 'max_redeem_percent' => 50, 'expiry_months' => 12,
            'tiers' => [['name' => 'Reguler', 'min_spend' => 0, 'multiplier' => 1], ['name' => 'Gold', 'min_spend' => 100000, 'multiplier' => 2]],
        ])->assertSessionHasNoErrors();
    }

    private function voucher(array $overrides = []): void
    {
        $this->post(route('loyalty.vouchers.store'), $overrides + ['code' => 'hemat', 'name' => 'Hemat', 'discount_kind' => 'fixed', 'discount_value' => 2000])->assertSessionHasNoErrors();
    }

    private function checkout(int $quantity, float $amount, array $extra = [])
    {
        return $this->postJson(route('pos.checkout'), $extra + [
            'client_transaction_id' => (string) Str::uuid(), 'customer_id' => $this->customerId,
            'items' => [['variant_id' => $this->variantId, 'quantity' => $quantity]],
            'cash_received' => 500000, 'payments' => [['method' => 'cash', 'amount' => $amount]],
        ]);
    }

    private function balance(): int
    {
        return (int) DB::table('customers')->where('id', $this->customerId)->value('loyalty_points');
    }

    public function test_purchase_earns_points_and_records_ledger(): void
    {
        $this->prepare();
        $this->checkout(5, 50000)->assertCreated();

        $this->assertSame(50, $this->balance());
        $this->assertSame(50, (int) DB::table('sales')->value('loyalty_points_earned'));
        $this->assertSame('earn', DB::table('loyalty_ledger')->value('type'));
        $this->assertSame(50.0, (float) DB::table('customers')->value('loyalty_spend') / 1000);
    }

    public function test_disabled_program_earns_nothing_and_rejects_redemption(): void
    {
        $this->prepare(false);
        $this->checkout(5, 50000)->assertCreated();
        $this->assertSame(0, $this->balance());
        $this->checkout(5, 50000, ['redeem_points' => 10])->assertStatus(422);
    }

    public function test_points_and_voucher_reduce_total_and_balance_follows_fifo(): void
    {
        $this->prepare();
        $this->voucher();
        $this->checkout(5, 50000)->assertCreated();

        $this->checkout(5, 50000, ['redeem_points' => 30, 'voucher_code' => 'HEMAT'])->assertStatus(422);
        $this->checkout(5, 45000, ['redeem_points' => 30, 'voucher_code' => 'hemat'])->assertCreated();

        $sale = DB::table('sales')->where('loyalty_points_redeemed', '>', 0)->first();
        $this->assertSame(45000.0, (float) $sale->grand_total);
        $this->assertSame(5000.0, (float) $sale->discount_total);
        $this->assertSame(3000.0, (float) $sale->loyalty_redeem_amount);
        $this->assertSame(2000.0, (float) $sale->voucher_amount);
        $this->assertSame(65, $this->balance());
        $this->assertSame([20, 45], DB::table('loyalty_ledger')->where('type', 'earn')->orderBy('remaining')->pluck('remaining')->map(fn ($value) => (int) $value)->all());
        $this->assertSame(1, (int) DB::table('loyalty_vouchers')->value('used_count'));
        $this->assertEquals(DB::table('journal_lines')->sum('debit'), DB::table('journal_lines')->sum('credit'));
    }

    public function test_redeem_is_limited_by_balance_and_percentage(): void
    {
        $this->prepare();
        $this->checkout(5, 50000)->assertCreated();
        $this->checkout(1, 10000, ['redeem_points' => 60])->assertStatus(422);
        $this->checkout(1, 10000, ['redeem_points' => 51])->assertStatus(422);
        $this->checkout(1, 5000, ['redeem_points' => 50])->assertCreated();
        $this->assertSame(5, $this->balance());
    }

    public function test_voucher_rules_minimum_purchase_and_once_per_customer(): void
    {
        $this->prepare();
        $this->voucher(['code' => 'MIN', 'min_purchase' => 30000, 'once_per_customer' => 1]);

        $this->checkout(1, 8000, ['voucher_code' => 'MIN'])->assertStatus(422);
        $this->checkout(4, 38000, ['voucher_code' => 'MIN'])->assertCreated();
        $this->checkout(4, 38000, ['voucher_code' => 'MIN'])->assertStatus(422);
        $this->checkout(1, 10000, ['voucher_code' => 'NOPE'])->assertStatus(422);
    }

    public function test_void_restores_points_and_voucher_and_removes_earned_points(): void
    {
        $this->prepare();
        $this->voucher();
        $this->checkout(5, 50000)->assertCreated();
        $this->checkout(5, 45000, ['redeem_points' => 30, 'voucher_code' => 'HEMAT'])->assertCreated();
        $saleId = DB::table('sales')->where('loyalty_points_redeemed', '>', 0)->value('id');

        $this->post(route('sales.void', $saleId), ['reason' => 'Salah input'])->assertSessionHasNoErrors();

        $this->assertSame(50, $this->balance());
        $this->assertSame(0, (int) DB::table('loyalty_vouchers')->value('used_count'));
        $this->assertNotNull(DB::table('loyalty_voucher_redemptions')->value('reversed_at'));
        $this->checkout(5, 48000, ['voucher_code' => 'HEMAT'])->assertCreated();
    }

    public function test_partial_return_pulls_back_points_proportionally(): void
    {
        $this->prepare();
        $this->checkout(10, 100000)->assertCreated();
        $this->assertSame(100, $this->balance());

        $tenant = DB::table('tenants')->first();
        $sale = DB::table('sales')->first();
        DB::transaction(fn () => LoyaltyEngine::reverseReturn($tenant, $sale, 25000.0, now()));

        $this->assertSame(75, $this->balance());
        $this->assertSame(25, (int) DB::table('sales')->value('loyalty_points_reversed'));
    }

    public function test_tier_multiplier_and_expiry_command(): void
    {
        $this->prepare();
        $this->checkout(10, 100000)->assertCreated();
        $this->checkout(5, 50000)->assertCreated();
        $this->assertSame(100 + 100, $this->balance());

        DB::table('loyalty_ledger')->where('type', 'earn')->update(['expires_at' => now()->subDay()]);
        $this->artisan('loyalty:expire')->assertSuccessful();

        $this->assertSame(0, $this->balance());
        $this->assertSame(0, (int) DB::table('loyalty_ledger')->where('type', 'earn')->sum('remaining'));
        $this->assertSame(2, DB::table('loyalty_ledger')->where('type', 'expire')->count());
    }

    public function test_preview_endpoint_and_manual_adjustment(): void
    {
        $this->prepare();
        $this->post(route('loyalty.adjust', $this->customerId), ['points' => 40, 'reason' => 'Bonus'])->assertSessionHasNoErrors();
        $this->assertSame(40, $this->balance());

        $this->postJson(route('pos.loyalty-preview'), ['customer_id' => $this->customerId, 'base' => 50000, 'redeem_points' => 20])
            ->assertOk()->assertJsonPath('points_amount', 2000)->assertJsonPath('balance', 40)->assertJsonPath('earn_points', 48);

        $this->post(route('loyalty.adjust', $this->customerId), ['points' => -100, 'reason' => 'Koreksi'])->assertSessionHasErrors('points');
        $this->post(route('loyalty.adjust', $this->customerId), ['points' => -15, 'reason' => 'Koreksi'])->assertSessionHasNoErrors();
        $this->assertSame(25, $this->balance());
        $this->get(route('loyalty.customer', $this->customerId))->assertOk()->assertSee('Budi');
        $this->get(route('loyalty.index'))->assertOk();
    }
}
