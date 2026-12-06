<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PricingControlsTest extends TestCase
{
    use RefreshDatabase;

    private string $nasiVariant;

    private string $tehVariant;

    private string $nasiProduct;

    private string $tehProduct;

    private string $customerId;

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Paket', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        foreach ([['Nasi Ayam', 10000, 6000], ['Es Teh', 5000, 1500]] as [$name, $price, $cost]) {
            $this->post(route('products.store'), ['name' => $name, 'unit_id' => DB::table('units')->value('id'), 'price' => $price, 'cost_price' => $cost, 'initial_stock' => 100])->assertRedirect(route('products.index'));
        }
        $this->nasiProduct = (string) DB::table('products')->where('name', 'Nasi Ayam')->value('id');
        $this->tehProduct = (string) DB::table('products')->where('name', 'Es Teh')->value('id');
        $this->nasiVariant = (string) DB::table('product_variants')->where('product_id', $this->nasiProduct)->value('id');
        $this->tehVariant = (string) DB::table('product_variants')->where('product_id', $this->tehProduct)->value('id');
        $this->post(route('shifts.open'), ['opening_cash' => 100000])->assertRedirect(route('pos.index'));
        $this->customerId = (string) Str::uuid();
        DB::table('customers')->insert(['id' => $this->customerId, 'tenant_id' => DB::table('tenants')->value('id'), 'name' => 'Rina Reseller', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function checkout(array $items, float $amount, array $extra = [], ?User $as = null)
    {
        $request = $as ? $this->actingAs($as) : $this;

        return $request->postJson(route('pos.checkout'), $extra + [
            'client_transaction_id' => (string) Str::uuid(),
            'items' => $items, 'cash_received' => 500000, 'payments' => [['method' => 'cash', 'amount' => $amount]],
        ]);
    }

    public function test_group_percent_discount_and_override_price_apply_for_assigned_customer(): void
    {
        $this->prepare();
        $this->post(route('price-groups.store'), ['name' => 'Reseller', 'discount_percent' => 10])->assertSessionHasNoErrors();
        $groupId = (string) DB::table('customer_groups')->value('id');
        $this->post(route('price-groups.members.store', $groupId), ['customer_id' => $this->customerId])->assertSessionHasNoErrors();

        $this->getJson(route('pos.customer-prices', ['customer_id' => $this->customerId]))->assertOk()->assertJsonPath('group', 'Reseller')->assertJsonPath('discount_percent', 10);

        $this->checkout([['variant_id' => $this->nasiVariant, 'quantity' => 5]], 50000, ['customer_id' => $this->customerId])->assertStatus(422);
        $this->checkout([['variant_id' => $this->nasiVariant, 'quantity' => 5]], 45000, ['customer_id' => $this->customerId])->assertCreated();
        $this->assertSame('Reseller', DB::table('sales')->value('price_group_name'));
        $this->assertSame(9000.0, (float) DB::table('sale_items')->value('unit_price'));

        $this->post(route('price-groups.overrides.store', $groupId), ['product_variant_id' => $this->nasiVariant, 'price' => 7000])->assertSessionHasNoErrors();
        $this->checkout([['variant_id' => $this->nasiVariant, 'quantity' => 2]], 14000, ['customer_id' => $this->customerId])->assertCreated();
        $this->checkout([['variant_id' => $this->nasiVariant, 'quantity' => 2]], 20000)->assertCreated();
        $this->assertEquals(DB::table('journal_lines')->sum('debit'), DB::table('journal_lines')->sum('credit'));
    }

    public function test_deleting_group_returns_customers_to_retail_price(): void
    {
        $this->prepare();
        $this->post(route('price-groups.store'), ['name' => 'Anggota', 'discount_percent' => 5])->assertSessionHasNoErrors();
        $groupId = (string) DB::table('customer_groups')->value('id');
        $this->post(route('price-groups.members.store', $groupId), ['customer_id' => $this->customerId])->assertSessionHasNoErrors();
        $this->delete(route('price-groups.destroy', $groupId))->assertRedirect(route('price-groups.index'));

        $this->assertNull(DB::table('customers')->where('id', $this->customerId)->value('customer_group_id'));
        $this->checkout([['variant_id' => $this->nasiVariant, 'quantity' => 1]], 10000, ['customer_id' => $this->customerId])->assertCreated();
    }

    public function test_discount_needs_manager_pin_for_cashier_above_limit(): void
    {
        $this->prepare();
        $this->put(route('approval-pin.update'), ['pin' => '1234', 'pin_confirmation' => '1234', 'password' => 'rahasia123'])->assertSessionHasNoErrors();
        $this->put(route('approval-pin.settings'), ['enabled' => 1, 'limit_percent' => 10])->assertSessionHasNoErrors();
        $this->post(route('staff.store'), ['name' => 'Budi', 'phone' => '081111111111', 'role' => 'cashier', 'password' => 'sandi12345', 'password_confirmation' => 'sandi12345'])->assertSessionHasNoErrors();
        $cashier = User::where('phone', '081111111111')->firstOrFail();
        $this->actingAs($cashier)->post(route('shifts.open'), ['opening_cash' => 50000])->assertRedirect(route('pos.index'));
        $items = [['variant_id' => $this->nasiVariant, 'quantity' => 1]];

        $this->checkout($items, 9000, ['discount' => 1000], $cashier)->assertCreated();
        $this->checkout($items, 7000, ['discount' => 3000], $cashier)->assertStatus(422)->assertJsonValidationErrors('approval_pin');
        $this->checkout($items, 7000, ['discount' => 3000, 'approval_pin' => '9999'], $cashier)->assertStatus(422);
        $this->checkout($items, 7000, ['discount' => 3000, 'approval_pin' => '1234'], $cashier)->assertCreated();

        $sale = DB::table('sales')->whereNotNull('discount_approved_by_user_id')->first();
        $this->assertNotNull($sale);
        $this->assertSame((string) DB::table('users')->where('phone', '081234567890')->value('id'), $sale->discount_approved_by_user_id);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'discount.approved')->count());
    }

    public function test_owner_discount_never_needs_pin_and_pin_is_hashed(): void
    {
        $this->prepare();
        $this->put(route('approval-pin.update'), ['pin' => '4321', 'pin_confirmation' => '4321', 'password' => 'salah'])->assertSessionHasErrors('password');
        $this->put(route('approval-pin.update'), ['pin' => '4321', 'pin_confirmation' => '4321', 'password' => 'rahasia123'])->assertSessionHasNoErrors();
        $this->put(route('approval-pin.settings'), ['enabled' => 1, 'limit_percent' => 0])->assertSessionHasNoErrors();

        $this->assertNotSame('4321', DB::table('users')->value('discount_pin_hash'));
        $this->checkout([['variant_id' => $this->nasiVariant, 'quantity' => 1]], 5000, ['discount' => 5000])->assertCreated();
        $this->assertNull(DB::table('sales')->value('discount_approved_by_user_id'));
    }

    private function bundle(float $price = 12000): void
    {
        $this->post(route('promos.store'), ['name' => 'Paket Nasi + Es Teh', 'type' => 'bundle', 'scope_type' => 'all', 'bundle_price' => $price,
            'bundle' => [['product_id' => $this->nasiProduct, 'quantity' => 1], ['product_id' => $this->tehProduct, 'quantity' => 1]]])->assertSessionHasNoErrors();
    }

    public function test_bundle_price_applies_per_complete_set_only(): void
    {
        $this->prepare();
        $this->bundle();

        $this->checkout([['variant_id' => $this->nasiVariant, 'quantity' => 1]], 10000)->assertCreated();
        $this->checkout([['variant_id' => $this->nasiVariant, 'quantity' => 1], ['variant_id' => $this->tehVariant, 'quantity' => 1]], 12000)->assertCreated();
        $this->checkout([['variant_id' => $this->nasiVariant, 'quantity' => 2], ['variant_id' => $this->tehVariant, 'quantity' => 1]], 22000)->assertCreated();
        $this->checkout([['variant_id' => $this->nasiVariant, 'quantity' => 2], ['variant_id' => $this->tehVariant, 'quantity' => 2]], 24000)->assertCreated();

        $this->assertSame([0.0, 3000.0, 3000.0, 6000.0], DB::table('sales')->orderBy('promo_total')->pluck('promo_total')->map(fn ($value) => (float) $value)->all());
        $this->assertSame('Paket Nasi + Es Teh', DB::table('sale_items')->where('promo_discount', '>', 0)->value('promo_name'));
        $this->assertEquals(DB::table('journal_lines')->sum('debit'), DB::table('journal_lines')->sum('credit'));
    }

    public function test_bundle_is_skipped_when_line_promo_is_better_and_needs_two_products(): void
    {
        $this->prepare();
        $this->bundle();
        $this->post(route('promos.store'), ['name' => 'Nasi setengah harga', 'type' => 'discount', 'scope_type' => 'product', 'scope_id' => $this->nasiProduct, 'discount_kind' => 'percent', 'discount_value' => 50])->assertSessionHasNoErrors();

        $this->checkout([['variant_id' => $this->nasiVariant, 'quantity' => 1], ['variant_id' => $this->tehVariant, 'quantity' => 1]], 10000)->assertCreated();
        $this->assertSame('Nasi setengah harga', DB::table('sale_items')->where('promo_discount', '>', 0)->value('promo_name'));

        $this->post(route('promos.store'), ['name' => 'Paket sendirian', 'type' => 'bundle', 'scope_type' => 'all', 'bundle_price' => 5000,
            'bundle' => [['product_id' => $this->nasiProduct, 'quantity' => 1]]])->assertSessionHasErrors('bundle');
    }
}
