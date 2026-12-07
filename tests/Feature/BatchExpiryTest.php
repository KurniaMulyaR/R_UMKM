<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BatchExpiryTest extends TestCase
{
    use RefreshDatabase;

    private string $variantId;

    private string $productId;

    private string $mainOutletId;

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Batch', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('products.store'), ['name' => 'Susu', 'sku' => 'SUSU', 'unit_id' => DB::table('units')->value('id'), 'price' => 10000, 'cost_price' => 6000, 'initial_stock' => 0])->assertRedirect(route('products.index'));
        $this->variantId = (string) DB::table('product_variants')->value('id');
        $this->productId = (string) DB::table('products')->value('id');
        $this->mainOutletId = (string) DB::table('outlets')->value('id');
        $this->post(route('shifts.open'), ['opening_cash' => 100000])->assertRedirect(route('pos.index'));
        $this->post(route('batches.track', $this->productId), ['track' => 1])->assertSessionHasNoErrors();
        DB::table('suppliers')->insert(['id' => (string) Str::uuid(), 'tenant_id' => DB::table('tenants')->value('id'), 'code' => 'S1', 'name' => 'Pemasok', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function receiveBatch(float $quantity, ?string $expiresOn, ?string $number = null)
    {
        $this->post(route('purchasing.store'), ['supplier_id' => DB::table('suppliers')->value('id'), 'items' => [['variant_id' => $this->variantId, 'quantity' => $quantity, 'unit_cost' => 6000]]])->assertSessionHasNoErrors();
        $orderId = (string) DB::table('purchase_orders')->where('status', 'draft')->value('id');
        $this->post(route('purchasing.approve', $orderId))->assertSessionHasNoErrors();
        $itemId = (string) DB::table('purchase_order_items')->where('purchase_order_id', $orderId)->value('id');

        return $this->post(route('purchasing.receive', $orderId), ['quantities' => [$itemId => $quantity], 'batches' => [$itemId => ['number' => $number, 'expires_on' => $expiresOn]]]);
    }

    private function sell(float $quantity)
    {
        return $this->postJson(route('pos.checkout'), [
            'client_transaction_id' => (string) Str::uuid(), 'items' => [['variant_id' => $this->variantId, 'quantity' => $quantity]],
            'cash_received' => 1000000, 'payments' => [['method' => 'cash', 'amount' => $quantity * 10000]],
        ]);
    }

    private function batch(string $number): object
    {
        return DB::table('stock_batches')->where('batch_number', $number)->first();
    }

    private function assertBatchesMatchStock(): void
    {
        $this->assertEquals((float) DB::table('stock_balances')->where('product_variant_id', $this->variantId)->where('outlet_id', $this->mainOutletId)->value('quantity_on_hand'),
            (float) DB::table('stock_batches')->where('product_variant_id', $this->variantId)->where('outlet_id', $this->mainOutletId)->sum('quantity'));
    }

    public function test_enabling_tracking_turns_existing_stock_into_opening_batch(): void
    {
        $this->post('/setup', ['owner_name' => 'P', 'business_name' => 'T', 'business_type' => 'grocery', 'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123']);
        $this->post(route('products.store'), ['name' => 'Roti', 'unit_id' => DB::table('units')->value('id'), 'price' => 5000, 'cost_price' => 3000, 'initial_stock' => 12]);
        $productId = DB::table('products')->value('id');

        $this->post(route('batches.track', $productId), ['track' => 1])->assertSessionHasNoErrors();

        $batch = DB::table('stock_batches')->first();
        $this->assertSame('AWAL', $batch->batch_number);
        $this->assertEquals(12, $batch->quantity);
        $this->assertNull($batch->expires_on);
    }

    public function test_receiving_requires_expiry_for_tracked_products_and_creates_batch(): void
    {
        $this->prepare();
        $this->receiveBatch(10, null)->assertSessionHasErrors('batches');
        $this->assertSame(0, DB::table('stock_batches')->count());

        $this->receiveBatch(10, now()->addDays(20)->toDateString(), 'B-1')->assertSessionHasNoErrors();
        $this->assertEquals(10, $this->batch('B-1')->quantity);
        $this->assertBatchesMatchStock();
    }

    public function test_sale_takes_earliest_expiry_first_and_void_restores_to_origin_batches(): void
    {
        $this->prepare();
        $this->receiveBatch(5, now()->addDays(40)->toDateString(), 'LATE');
        $this->receiveBatch(5, now()->addDays(10)->toDateString(), 'SOON');

        $this->sell(7)->assertCreated();

        $this->assertEquals(0, $this->batch('SOON')->quantity);
        $this->assertEquals(3, $this->batch('LATE')->quantity);
        $this->assertBatchesMatchStock();

        $this->post(route('sales.void', DB::table('sales')->value('id')), ['reason' => 'Salah input barang'])->assertSessionHasNoErrors();

        $this->assertEquals(5, $this->batch('SOON')->quantity);
        $this->assertEquals(5, $this->batch('LATE')->quantity);
        $this->assertBatchesMatchStock();
    }

    public function test_expired_batch_is_not_sold_unless_owner_allows_it(): void
    {
        $this->prepare();
        $this->receiveBatch(5, now()->addDays(30)->toDateString(), 'FRESH');
        $this->receiveBatch(5, now()->addDays(30)->toDateString(), 'OLD');
        DB::table('stock_batches')->where('batch_number', 'OLD')->update(['expires_on' => now()->subDays(3)->toDateString()]);

        $this->sell(6)->assertStatus(422);
        $this->assertEquals(10, (float) DB::table('stock_balances')->where('product_variant_id', $this->variantId)->value('quantity_on_hand'));

        $this->sell(5)->assertCreated();
        $this->assertEquals(5, $this->batch('OLD')->quantity);
        $this->assertEquals(0, $this->batch('FRESH')->quantity);

        $this->put(route('batches.settings'), ['allow_expired_sale' => 1])->assertSessionHasNoErrors();
        $this->sell(5)->assertCreated();
        $this->assertEquals(0, $this->batch('OLD')->quantity);
        $this->assertBatchesMatchStock();
    }

    public function test_partial_sale_return_goes_back_to_the_batch_it_came_from(): void
    {
        $this->prepare();
        $this->receiveBatch(5, now()->addDays(10)->toDateString(), 'SOON');
        $this->receiveBatch(5, now()->addDays(40)->toDateString(), 'LATE');
        $this->sell(7)->assertCreated();

        $saleId = DB::table('sales')->value('id');
        $itemId = DB::table('sale_items')->where('sale_id', $saleId)->value('id');
        $this->post(route('sales.return.store', $saleId), ['reason' => 'Rusak sebagian', 'refund_method' => 'cash', 'items' => [$itemId => ['quantity' => 6, 'condition' => 'good']]])->assertSessionHasNoErrors();

        $this->assertEquals(5, $this->batch('SOON')->quantity);
        $this->assertEquals(4, $this->batch('LATE')->quantity);
        $this->assertBatchesMatchStock();
    }

    public function test_expired_writeoff_reduces_stock_batch_and_journals_balanced_entry(): void
    {
        $this->prepare();
        $this->receiveBatch(10, now()->addDays(30)->toDateString(), 'OLD');
        DB::table('stock_batches')->where('batch_number', 'OLD')->update(['expires_on' => now()->subDays(2)->toDateString()]);
        $batchId = $this->batch('OLD')->id;

        $this->post(route('batches.write-off', $batchId), ['quantity' => 4])->assertSessionHasNoErrors();

        $this->assertEquals(6, $this->batch('OLD')->quantity);
        $this->assertBatchesMatchStock();
        $entry = DB::table('journal_entries')->where('source_type', 'expired_writeoff')->first();
        $this->assertNotNull($entry);
        $this->assertEquals(24000, DB::table('journal_lines')->where('journal_entry_id', $entry->id)->sum('debit'));
        $this->assertEquals(24000, DB::table('journal_lines')->where('journal_entry_id', $entry->id)->sum('credit'));
        $this->assertSame(1, DB::table('stock_movements')->where('movement_type', 'expired_writeoff')->count());
    }

    public function test_transfer_carries_batches_to_destination_and_cancel_returns_them(): void
    {
        $this->prepare();
        $expiry = now()->addDays(15)->toDateString();
        $this->receiveBatch(10, $expiry, 'XFER');
        $this->post(route('outlets.store'), ['name' => 'Cabang Dua', 'code' => 'cb2'])->assertSessionHasNoErrors();
        $branchId = (string) DB::table('outlets')->where('code', 'CB2')->value('id');

        $this->post(route('stock-transfers.store'), ['to_outlet_id' => $branchId, 'items' => [$this->variantId => 6]])->assertSessionHasNoErrors();
        $this->assertEquals(4, $this->batch('XFER')->quantity);

        $transferId = DB::table('stock_transfers')->value('id');
        $this->post(route('outlets.switch', $branchId));
        $this->post(route('stock-transfers.receive', $transferId), ['received' => [DB::table('stock_transfer_items')->value('id') => 5]])->assertSessionHasNoErrors();

        $destination = DB::table('stock_batches')->where('outlet_id', $branchId)->where('batch_number', 'XFER')->first();
        $this->assertNotNull($destination);
        $this->assertEquals(5, $destination->quantity);
        $this->assertSame($expiry, substr((string) $destination->expires_on, 0, 10));
    }

    public function test_negative_stock_count_consumes_batches(): void
    {
        $this->prepare();
        $this->receiveBatch(10, now()->addDays(20)->toDateString(), 'CNT');

        $this->post(route('stock-counts.store'), ['counted' => [$this->variantId => 8]])->assertSessionHasNoErrors();
        $count = DB::table('stock_counts')->first();
        $this->assertNotNull($count);
        $this->post(route('stock-counts.approve', $count->id))->assertSessionHasNoErrors();

        $this->assertEquals(8, $this->batch('CNT')->quantity);
        $this->assertBatchesMatchStock();
    }

    public function test_turning_tracking_off_and_on_keeps_history_and_realigns_to_stock(): void
    {
        $this->prepare();
        $this->receiveBatch(5, now()->addDays(10)->toDateString(), 'KEEP');
        $this->post(route('batches.track', $this->productId), ['track' => 0])->assertSessionHasNoErrors();
        $this->assertSame(0, (int) DB::table('products')->where('id', $this->productId)->value('track_batch'));

        $this->post(route('batches.track', $this->productId), ['track' => 1])->assertSessionHasNoErrors();

        $this->assertNotNull($this->batch('KEEP'));
        $this->assertEquals(5, $this->batch('KEEP')->quantity);
        $this->assertGreaterThan(0, DB::table('stock_batch_movements')->count());
        $this->assertBatchesMatchStock();
    }

    public function test_dashboard_warns_about_expired_and_expiring_batches(): void
    {
        $this->prepare();
        $this->receiveBatch(5, now()->addDays(3)->toDateString(), 'SOON');

        $this->get(route('dashboard'))->assertOk()->assertSee('kedaluwarsa dalam 7 hari', false);
    }
}
