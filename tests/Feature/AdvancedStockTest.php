<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdvancedStockTest extends TestCase
{
    use RefreshDatabase;

    private string $teaVariantId;

    private string $sugarVariantId;

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Stok', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $unitId = DB::table('units')->value('id');
        $this->post(route('products.store'), ['name' => 'Teh', 'sku' => 'TEH', 'unit_id' => $unitId, 'price' => 5000, 'cost_price' => 3000, 'initial_stock' => 10])->assertRedirect(route('products.index'));
        $this->post(route('products.store'), ['name' => 'Gula', 'sku' => 'GULA', 'unit_id' => $unitId, 'price' => 15000, 'cost_price' => 10000, 'initial_stock' => 7])->assertRedirect(route('products.index'));
        $this->teaVariantId = (string) DB::table('product_variants')->where('sku', 'TEH')->value('id');
        $this->sugarVariantId = (string) DB::table('product_variants')->where('sku', 'GULA')->value('id');
        $this->post(route('shifts.open'), ['opening_cash' => 100000])->assertRedirect(route('pos.index'));
    }

    private function createKit(): string
    {
        $this->post(route('kits.store'), [
            'name' => 'Paket Hemat', 'sku' => 'PAKET-1', 'unit_id' => DB::table('units')->value('id'), 'price' => 20000,
            'lines' => [['component_variant_id' => $this->teaVariantId, 'quantity' => 2], ['component_variant_id' => $this->sugarVariantId, 'quantity' => 1]],
        ])->assertSessionHasNoErrors();

        return (string) DB::table('product_variants')->where('sku', 'PAKET-1')->value('id');
    }

    private function onHand(string $variantId): float
    {
        return (float) DB::table('stock_balances')->where('product_variant_id', $variantId)->value('quantity_on_hand');
    }

    public function test_kit_available_quantity_is_limited_by_scarcest_component(): void
    {
        $this->prepare();
        $this->createKit();

        $this->get(route('kits.index'))->assertOk()->assertSee('5 paket');
    }

    public function test_selling_a_kit_deducts_components_and_void_restores_them(): void
    {
        $this->prepare();
        $kitId = $this->createKit();

        $this->postJson(route('pos.checkout'), [
            'client_transaction_id' => (string) Str::uuid(), 'items' => [['variant_id' => $kitId, 'quantity' => 2]],
            'cash_received' => 40000, 'payments' => [['method' => 'cash', 'amount' => 40000]],
        ])->assertCreated();

        $this->assertEquals(6, $this->onHand($this->teaVariantId));
        $this->assertEquals(5, $this->onHand($this->sugarVariantId));
        $this->assertEquals(0, $this->onHand($kitId));

        $saleId = DB::table('sales')->value('id');
        $this->post(route('sales.void', $saleId), ['reason' => 'Salah input paket'])->assertSessionHasNoErrors();

        $this->assertEquals(10, $this->onHand($this->teaVariantId));
        $this->assertEquals(7, $this->onHand($this->sugarVariantId));
    }

    public function test_returning_a_kit_restocks_components_and_their_batches(): void
    {
        $this->prepare();
        $teaProductId = DB::table('product_variants')->where('id', $this->teaVariantId)->value('product_id');
        $this->post(route('batches.track', $teaProductId), ['track' => 1])->assertSessionHasNoErrors();
        $kitId = $this->createKit();

        $this->postJson(route('pos.checkout'), [
            'client_transaction_id' => (string) Str::uuid(), 'items' => [['variant_id' => $kitId, 'quantity' => 2]],
            'cash_received' => 40000, 'payments' => [['method' => 'cash', 'amount' => 40000]],
        ])->assertCreated();
        $this->assertEquals(6, $this->onHand($this->teaVariantId));
        $this->assertEquals(6, (float) DB::table('stock_batches')->where('product_variant_id', $this->teaVariantId)->sum('quantity'));

        $saleId = DB::table('sales')->value('id');
        $itemId = DB::table('sale_items')->where('sale_id', $saleId)->value('id');
        $this->post(route('sales.return.store', $saleId), ['reason' => 'Paket dikembalikan', 'refund_method' => 'cash', 'items' => [$itemId => ['quantity' => 1, 'condition' => 'good']]])->assertSessionHasNoErrors();

        $this->assertEquals(8, $this->onHand($this->teaVariantId));
        $this->assertEquals(6, $this->onHand($this->sugarVariantId));
        $this->assertEquals(8, (float) DB::table('stock_batches')->where('product_variant_id', $this->teaVariantId)->sum('quantity'));
        $debit = DB::table('journal_entries')->where('source_type', 'sale_return')->first();
        $this->assertEquals(DB::table('journal_lines')->where('journal_entry_id', $debit->id)->sum('debit'), DB::table('journal_lines')->where('journal_entry_id', $debit->id)->sum('credit'));
    }

    public function test_kit_sale_is_rejected_when_a_component_is_short(): void
    {
        $this->prepare();
        $kitId = $this->createKit();

        $this->postJson(route('pos.checkout'), [
            'client_transaction_id' => (string) Str::uuid(), 'items' => [['variant_id' => $kitId, 'quantity' => 6]],
            'cash_received' => 120000, 'payments' => [['method' => 'cash', 'amount' => 120000]],
        ])->assertStatus(422);

        $this->assertEquals(10, $this->onHand($this->teaVariantId));
    }

    public function test_kit_cannot_use_another_kit_or_non_stock_item_as_component(): void
    {
        $this->prepare();
        $kitId = $this->createKit();

        $this->post(route('kits.store'), [
            'name' => 'Paket Bersarang', 'unit_id' => DB::table('units')->value('id'), 'price' => 1000,
            'lines' => [['component_variant_id' => $kitId, 'quantity' => 1]],
        ])->assertSessionHasErrors('lines');
    }

    public function test_editing_kit_through_product_form_cannot_turn_on_stock_tracking(): void
    {
        $this->prepare();
        $kitId = $this->createKit();
        $productId = DB::table('product_variants')->where('id', $kitId)->value('product_id');

        $this->put(route('products.update', $productId), ['name' => 'Paket Hemat', 'sku' => 'PAKET-1', 'unit_id' => DB::table('units')->value('id'), 'price' => 20000, 'track_stock' => 1])->assertSessionHasNoErrors();

        $this->assertSame(0, (int) DB::table('products')->where('id', $productId)->value('track_stock'));
    }

    public function test_reorder_suggestion_accounts_for_open_orders_and_creates_draft_per_supplier(): void
    {
        $this->prepare();
        $supplierA = (string) Str::uuid();
        $supplierB = (string) Str::uuid();
        foreach ([[$supplierA, 'Pemasok A', 'SA'], [$supplierB, 'Pemasok B', 'SB']] as [$id, $name, $code]) {
            DB::table('suppliers')->insert(['id' => $id, 'tenant_id' => DB::table('tenants')->value('id'), 'code' => $code, 'name' => $name, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        $teaProductId = DB::table('product_variants')->where('id', $this->teaVariantId)->value('product_id');
        $sugarProductId = DB::table('product_variants')->where('id', $this->sugarVariantId)->value('product_id');
        $this->put(route('reorder.settings'), ['rows' => [
            $teaProductId => ['min_stock' => 12, 'max_stock' => 30, 'supplier_id' => $supplierA],
            $sugarProductId => ['min_stock' => 8, 'max_stock' => 20, 'supplier_id' => $supplierB],
        ]])->assertSessionHasNoErrors();

        $this->get(route('reorder.index'))->assertOk()->assertSee('Teh')->assertSee('Gula');

        $this->post(route('reorder.drafts'), ['items' => [
            $this->teaVariantId => ['selected' => 1, 'quantity' => 20],
            $this->sugarVariantId => ['selected' => 1, 'quantity' => 13],
        ]])->assertRedirect(route('purchasing.index'));

        $this->assertSame(2, DB::table('purchase_orders')->count());
        $this->assertSame(2, DB::table('purchase_orders')->where('status', 'draft')->count());
        $this->assertNull(DB::table('purchase_orders')->whereNotNull('sent_at')->first());

        $suggestions = app(\App\Http\Controllers\ReorderController::class)->rows((string) DB::table('tenants')->value('id'), (string) DB::table('outlets')->value('id'))->keyBy('variant_id');
        $this->assertEquals(0.0, $suggestions[$this->teaVariantId]->suggested);
        $this->assertEquals(20.0, $suggestions[$this->teaVariantId]->incoming);
    }

    public function test_reorder_rejects_max_below_min_and_skips_items_without_supplier(): void
    {
        $this->prepare();
        $teaProductId = DB::table('product_variants')->where('id', $this->teaVariantId)->value('product_id');
        $this->put(route('reorder.settings'), ['rows' => [$teaProductId => ['min_stock' => 10, 'max_stock' => 5]]])->assertSessionHasErrors('rows');

        $this->post(route('reorder.drafts'), ['items' => [$this->teaVariantId => ['selected' => 1, 'quantity' => 5]]])->assertSessionHasErrors('items');
        $this->assertSame(0, DB::table('purchase_orders')->count());
    }

    public function test_warehouse_cannot_sell_and_has_no_pos(): void
    {
        $this->prepare();
        $this->post(route('outlets.store'), ['name' => 'Gudang Pusat', 'code' => 'GDG', 'location_type' => 'warehouse'])->assertSessionHasNoErrors();
        $warehouseId = (string) DB::table('outlets')->where('code', 'GDG')->value('id');
        $this->assertSame('warehouse', DB::table('outlets')->where('id', $warehouseId)->value('location_type'));

        $this->post(route('outlets.switch', $warehouseId))->assertRedirect();
        $this->get(route('pos.index'))->assertRedirect(route('dashboard'));
        $this->post(route('shifts.open'), ['opening_cash' => 1000])->assertSessionHasErrors('shift');
        $this->postJson(route('pos.checkout'), [
            'client_transaction_id' => (string) Str::uuid(), 'items' => [['variant_id' => $this->teaVariantId, 'quantity' => 1]],
            'cash_received' => 5000, 'payments' => [['method' => 'cash', 'amount' => 5000]],
        ])->assertStatus(422);
    }
}
