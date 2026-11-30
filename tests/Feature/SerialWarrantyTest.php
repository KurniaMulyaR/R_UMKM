<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SerialWarrantyTest extends TestCase
{
    use RefreshDatabase;

    private string $variantId;

    private string $productId;

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Elektronik', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('products.store'), [
            'name' => 'Headset', 'unit_id' => DB::table('units')->value('id'), 'price' => 150000, 'cost_price' => 90000, 'initial_stock' => 5,
        ])->assertRedirect(route('products.index'));
        $this->post(route('shifts.open'), ['opening_cash' => 100000])->assertRedirect(route('pos.index'));
        $this->variantId = (string) DB::table('product_variants')->value('id');
        $this->productId = (string) DB::table('products')->value('id');
        $this->post(route('serials.product', $this->productId), ['track_serial' => 1, 'warranty_months' => 12])->assertSessionHasNoErrors();
        $this->post(route('serials.store'), ['variant_id' => $this->variantId, 'serials' => "SN-001\nSN-002\nSN-003"])->assertSessionHasNoErrors();
    }

    private function checkout(array $serials, int $quantity): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('pos.checkout'), [
            'client_transaction_id' => (string) Str::uuid(),
            'items' => [['variant_id' => $this->variantId, 'quantity' => $quantity, 'serials' => $serials]],
            'cash_received' => 500000, 'payments' => [['method' => 'cash', 'amount' => 150000 * $quantity]],
        ]);
    }

    public function test_tracked_product_needs_matching_serials_and_sets_warranty_on_sale(): void
    {
        $this->prepare();

        $this->checkout(['SN-001'], 2)->assertStatus(422);
        $this->assertSame(0, DB::table('sales')->count());
        $this->assertSame(3, DB::table('product_serials')->where('status', 'in_stock')->count());

        $this->checkout(['SN-001', 'SN-002'], 2)->assertCreated();
        $sold = DB::table('product_serials')->where('serial_number', 'SN-001')->first();
        $this->assertSame('sold', $sold->status);
        $this->assertNotNull($sold->sale_id);
        $this->assertSame(now('Asia/Jakarta')->addMonthsNoOverflow(12)->toDateString(), $sold->warranty_until);
        $this->assertSame(1, DB::table('product_serials')->where('status', 'in_stock')->count());
        $this->assertSame(3.0, (float) DB::table('stock_balances')->where('product_variant_id', $this->variantId)->value('quantity_on_hand'));
    }

    public function test_sold_or_unknown_serial_is_rejected_and_nothing_is_saved(): void
    {
        $this->prepare();
        $this->checkout(['SN-001'], 1)->assertCreated();

        $this->checkout(['SN-001'], 1)->assertStatus(422);
        $this->checkout(['SN-999'], 1)->assertStatus(422);
        $this->assertSame(1, DB::table('sales')->count());
        $this->assertSame(4.0, (float) DB::table('stock_balances')->where('product_variant_id', $this->variantId)->value('quantity_on_hand'));
    }

    public function test_void_releases_serials_back_to_stock(): void
    {
        $this->prepare();
        $this->checkout(['SN-002'], 1)->assertCreated();
        $saleId = (string) DB::table('sales')->value('id');

        $this->post(route('sales.void', $saleId), ['reason' => 'Salah input'])->assertSessionHasNoErrors();

        $serial = DB::table('product_serials')->where('serial_number', 'SN-002')->first();
        $this->assertSame('in_stock', $serial->status);
        $this->assertNull($serial->sale_id);
        $this->assertNull($serial->warranty_until);
    }

    public function test_duplicate_registration_and_warranty_claim(): void
    {
        $this->prepare();
        $this->post(route('serials.store'), ['variant_id' => $this->variantId, 'serials' => "sn-001\nSN-010"])->assertSessionHasErrors('serials');
        $this->assertSame(3, DB::table('product_serials')->count());

        $this->checkout(['SN-003'], 1)->assertCreated();
        $serialId = (string) DB::table('product_serials')->where('serial_number', 'SN-003')->value('id');
        $this->get(route('serials.show', $serialId))->assertOk()->assertSee('Masih berlaku');
        $this->post(route('serials.claims.store', $serialId), ['issue' => 'Suara pecah'])->assertSessionHasNoErrors();
        $claim = DB::table('warranty_claims')->first();
        $this->assertTrue((bool) $claim->in_warranty);
        $this->post(route('serials.claims.update', $claim->id), ['status' => 'replaced', 'resolution' => 'Unit diganti'])->assertSessionHasNoErrors();
        $this->assertSame('replaced', DB::table('warranty_claims')->value('status'));
        $this->get(route('serials.index', ['q' => 'SN-003']))->assertOk()->assertSee('SN-003');
    }

    public function test_cannot_turn_off_tracking_while_serials_in_stock(): void
    {
        $this->prepare();
        $this->post(route('serials.product', $this->productId), ['warranty_months' => 0])->assertSessionHasErrors('track_serial');
        $this->assertTrue((bool) DB::table('products')->where('id', $this->productId)->value('track_serial'));
    }
}
