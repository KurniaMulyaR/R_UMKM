<?php

namespace Tests\Feature;

use App\Support\AiPurchaseDrafter;
use App\Support\ProductMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PurchaseScanTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private string $supplierId;

    private string $variantId;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function prepare(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 10:00', 'Asia/Jakarta'));
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Nota', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ]);
        $this->put(route('ai.settings.save'), ['enabled' => 1, 'model' => 'claude-haiku-5-5', 'api_key' => 'sk-ant-test-key-1234567890abcd'])->assertSessionHasNoErrors();
        $this->post(route('products.store'), ['name' => 'Teh Botol 450ml', 'unit_id' => DB::table('units')->value('id'), 'price' => 10000, 'cost_price' => 6000, 'initial_stock' => 5]);
        $this->variantId = (string) DB::table('product_variants')->value('id');
        $this->post(route('purchasing.suppliers.store'), ['name' => 'Agen Teh Sejahtera', 'phone' => '081200000009'])->assertSessionHasNoErrors();
        $this->supplierId = (string) DB::table('suppliers')->value('id');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function toolUse(array $input): array
    {
        return ['stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 300, 'output_tokens' => 90], 'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'baca_nota_pembelian', 'input' => $input]]];
    }

    /** @return array<string, mixed> */
    private function invoice(): array
    {
        return ['pemasok' => 'TOKO AGEN TEH SEJAHTERA', 'nomor_nota' => 'INV-0042', 'tanggal' => '2026-06-14', 'total' => 120000,
            'item' => [['nama' => 'Teh Botol 450 ml', 'jumlah' => 20, 'satuan' => 'pcs', 'harga_satuan' => 6000, 'jumlah_harga' => 120000]]];
    }

    public function test_matcher_scores_and_separates_different_sizes(): void
    {
        $this->assertSame(1.0, ProductMatcher::similarity('Teh Botol 450ml', 'teh botol 450 ml'));
        $this->assertLessThanOrEqual(0.55, ProductMatcher::similarity('Teh Botol 450ml', 'Teh Botol 1500ml'));
        $supplier = ProductMatcher::matchSupplier([(object) ['id' => 'a', 'name' => 'Agen Teh Sejahtera'], (object) ['id' => 'b', 'name' => 'Grosir Plastik']], 'PT. Agen Teh Sejahtera');
        $this->assertSame('a', $supplier['id']);
        $this->assertNull(ProductMatcher::matchSupplier([(object) ['id' => 'b', 'name' => 'Grosir Plastik']], 'Toko Roti Manis'));
        $catalog = [['id' => 'x', 'label' => 'Teh Botol 450ml', 'sku' => null, 'pack' => 1], ['id' => 'y', 'label' => 'Teh Botol 1500ml', 'sku' => null, 'pack' => 1]];
        $this->assertSame('x', ProductMatcher::autoPick(ProductMatcher::matchProducts($catalog, 'Teh Botol 450 ml')));
        $this->assertNull(ProductMatcher::autoPick(ProductMatcher::matchProducts($catalog, 'Teh Botol')));
    }

    public function test_sanitize_derives_price_and_warns_on_inconsistent_numbers(): void
    {
        $result = AiPurchaseDrafter::sanitize(['pemasok' => '<b>Agen</b>', 'tanggal' => '2099-01-01', 'total' => 500000, 'item' => [
            ['nama' => 'Gula', 'jumlah' => 10, 'jumlah_harga' => 150000],
            ['nama' => 'Kopi', 'jumlah' => 2, 'harga_satuan' => 1000, 'jumlah_harga' => 9000],
            ['nama' => '', 'jumlah' => 3], ['nama' => 'Nol', 'jumlah' => 0],
        ]], Carbon::parse('2026-06-15', 'Asia/Jakarta'));

        $this->assertCount(2, $result['lines']);
        $this->assertEquals(15000.0, $result['lines'][0]['unit_cost']);
        $this->assertSame('Agen', $result['supplier_name']);
        $this->assertNull($result['invoice_date']);
        $this->assertGreaterThanOrEqual(3, count($result['warnings']));
    }

    public function test_scan_matches_supplier_and_product_and_saves_nothing(): void
    {
        $this->prepare();
        Http::fake(['api.anthropic.com/*' => Http::response($this->toolUse($this->invoice()))]);

        $this->post(route('purchasing.scan'), ['photo' => UploadedFile::fake()->createWithContent('nota.png', base64_decode(self::PNG))])->assertRedirect(route('purchasing.scan.review'));

        $this->assertSame(0, DB::table('purchase_orders')->count());
        $sent = Http::recorded()[0][0]->data();
        $this->assertSame(['type' => 'tool', 'name' => 'baca_nota_pembelian'], $sent['tool_choice']);
        $this->assertSame('image', $sent['messages'][0]['content'][0]['type']);
        $this->assertSame('draft_purchase', DB::table('ai_requests')->value('feature'));
        $this->get(route('purchasing.scan.review'))->assertOk()->assertSee('INV-0042')->assertSee('Teh Botol 450ml')
            ->assertSee('value="'.$this->supplierId.'" selected', false)->assertSee('value="'.$this->variantId.'" selected', false);
    }

    public function test_confirming_creates_draft_po_with_invoice_and_remembers_alias(): void
    {
        $this->prepare();
        Http::fake(['api.anthropic.com/*' => Http::response($this->toolUse($this->invoice()))]);
        $this->post(route('purchasing.scan'), ['text' => 'nota agen teh'])->assertRedirect(route('purchasing.scan.review'));

        $this->post(route('purchasing.scan.create'), ['supplier_id' => $this->supplierId, 'supplier_invoice_number' => 'INV-0042', 'supplier_invoice_date' => '2026-06-14',
            'items' => [['include' => 1, 'name' => 'Teh Botol 450 ml', 'variant_id' => $this->variantId, 'quantity' => 20, 'unit_cost' => 6000]]])->assertSessionHasNoErrors();

        $order = DB::table('purchase_orders')->first();
        $this->assertSame('draft', $order->status);
        $this->assertSame('INV-0042', $order->supplier_invoice_number);
        $this->assertSame('scan', $order->source);
        $this->assertEquals(120000.0, (float) $order->total);
        $this->assertSame(1, DB::table('purchase_item_aliases')->where('supplier_id', $this->supplierId)->where('product_variant_id', $this->variantId)->count());
        $this->assertSame(5.0, (float) DB::table('stock_balances')->value('quantity_on_hand'));
    }

    public function test_duplicate_invoice_is_blocked_until_confirmed(): void
    {
        $this->prepare();
        $payload = ['supplier_id' => $this->supplierId, 'supplier_invoice_number' => 'INV-0042',
            'items' => [['include' => 1, 'name' => 'Teh', 'variant_id' => $this->variantId, 'quantity' => 2, 'unit_cost' => 6000]]];
        $this->post(route('purchasing.scan.create'), $payload)->assertSessionHasNoErrors();
        $this->post(route('purchasing.scan.create'), $payload)->assertSessionHasErrors('items');
        $this->assertSame(1, DB::table('purchase_orders')->count());
        $this->post(route('purchasing.scan.create'), $payload + ['confirm_duplicate' => 1])->assertSessionHasNoErrors();
        $this->assertSame(2, DB::table('purchase_orders')->count());
    }

    public function test_unmatched_or_unchecked_rows_are_rejected(): void
    {
        $this->prepare();
        $this->post(route('purchasing.scan.create'), ['supplier_id' => $this->supplierId, 'items' => [['include' => 1, 'name' => 'Aneh', 'quantity' => 1, 'unit_cost' => 100]]])->assertSessionHasErrors('items');
        $this->post(route('purchasing.scan.create'), ['supplier_id' => $this->supplierId, 'items' => [['name' => 'Aneh', 'quantity' => 1, 'unit_cost' => 100]]])->assertSessionHasErrors('items');
        $this->assertSame(0, DB::table('purchase_orders')->count());
    }

    public function test_pack_unit_is_converted_using_pack_size(): void
    {
        $this->prepare();
        DB::table('products')->update(['purchase_pack_size' => 24]);
        Http::fake(['api.anthropic.com/*' => Http::response($this->toolUse(['pemasok' => 'Agen Teh Sejahtera', 'item' => [['nama' => 'Teh Botol 450ml', 'jumlah' => 2, 'satuan' => 'dus', 'harga_satuan' => 144000]]]))]);

        $this->post(route('purchasing.scan'), ['text' => 'nota']);

        $line = session('purchase_scan')['lines'][0];
        $this->assertEquals(48.0, $line['quantity']);
        $this->assertEquals(6000.0, $line['unit_cost']);
        $this->assertNotNull($line['note']);
    }

    public function test_receive_now_approves_receives_and_creates_bill_and_journal(): void
    {
        $this->prepare();
        $this->post(route('purchasing.scan.create'), ['supplier_id' => $this->supplierId, 'supplier_invoice_number' => 'INV-7', 'receive_now' => 1,
            'items' => [['include' => 1, 'name' => 'Teh', 'variant_id' => $this->variantId, 'quantity' => 20, 'unit_cost' => 6000]]])->assertSessionHasNoErrors();

        $order = DB::table('purchase_orders')->first();
        $this->assertSame('received', $order->status);
        $this->assertSame(25.0, (float) DB::table('stock_balances')->value('quantity_on_hand'));
        $bill = DB::table('supplier_bills')->first();
        $this->assertSame('INV-7', $bill->supplier_invoice_number);
        $this->assertEquals(120000.0, (float) $bill->total);
        $this->assertSame(1, DB::table('goods_receipts')->count());
        $this->assertSame(1, DB::table('journal_entries')->where('source_type', 'goods_receipt')->count());
    }

    public function test_receive_now_failure_rolls_back_everything(): void
    {
        $this->prepare();
        DB::table('products')->update(['track_batch' => true]);

        $this->post(route('purchasing.scan.create'), ['supplier_id' => $this->supplierId, 'receive_now' => 1,
            'items' => [['include' => 1, 'name' => 'Teh', 'variant_id' => $this->variantId, 'quantity' => 20, 'unit_cost' => 6000]]])->assertSessionHasErrors('batches');

        $this->assertSame(0, DB::table('purchase_orders')->count());
        $this->assertSame(0, DB::table('goods_receipts')->count());
        $this->assertSame(5.0, (float) DB::table('stock_balances')->value('quantity_on_hand'));

        $this->post(route('purchasing.scan.create'), ['supplier_id' => $this->supplierId, 'receive_now' => 1,
            'items' => [['include' => 1, 'name' => 'Teh', 'variant_id' => $this->variantId, 'quantity' => 20, 'unit_cost' => 6000, 'expires_on' => '2027-06-01', 'batch_number' => 'B1']]])->assertSessionHasNoErrors();
        $this->assertSame(25.0, (float) DB::table('stock_balances')->value('quantity_on_hand'));
    }

    public function test_unmatched_row_can_create_new_product_with_zero_stock_then_receive(): void
    {
        $this->prepare();
        $unitId = (string) DB::table('units')->value('id');
        $payload = ['supplier_id' => $this->supplierId, 'items' => [['include' => 1, 'name' => 'Kopi Bubuk 200g', 'variant_id' => '__new__', 'quantity' => 10, 'unit_cost' => 12000,
            'new_name' => 'Kopi Bubuk 200g', 'new_unit_id' => $unitId, 'new_price' => 15000]]];

        $this->post(route('purchasing.scan.create'), $payload + ['receive_now' => 1])->assertSessionHasNoErrors();

        $product = DB::table('products')->where('name', 'Kopi Bubuk 200g')->first();
        $variant = DB::table('product_variants')->where('product_id', $product->id)->first();
        $this->assertTrue((bool) $product->track_stock);
        $this->assertEquals(12000.0, (float) $variant->cost_price);
        $this->assertEquals(15000.0, (float) DB::table('product_prices')->where('product_variant_id', $variant->id)->value('price'));
        $this->assertSame(10.0, (float) DB::table('stock_balances')->where('product_variant_id', $variant->id)->value('quantity_on_hand'));
        $this->assertSame($variant->id, DB::table('purchase_item_aliases')->value('product_variant_id'));
    }

    public function test_new_product_with_existing_name_is_rejected_and_nothing_is_saved(): void
    {
        $this->prepare();
        $unitId = (string) DB::table('units')->value('id');

        $this->post(route('purchasing.scan.create'), ['supplier_id' => $this->supplierId, 'items' => [['include' => 1, 'name' => 'x', 'variant_id' => '__new__', 'quantity' => 1, 'unit_cost' => 100,
            'new_name' => 'teh botol 450ml', 'new_unit_id' => $unitId, 'new_price' => 200]]])->assertSessionHasErrors('items');

        $this->assertSame(1, DB::table('products')->count());
        $this->assertSame(0, DB::table('purchase_orders')->count());
    }

    public function test_new_product_takes_category_sku_and_barcode_and_rejects_duplicates(): void
    {
        $this->prepare();
        $unitId = (string) DB::table('units')->value('id');
        $this->post(route('products.categories.store'), ['category_name' => 'Minuman'])->assertSessionHasNoErrors();
        $categoryId = (string) DB::table('product_categories')->where('name', 'Minuman')->value('id');
        $row = fn (array $extra) => ['include' => 1, 'name' => 'Sirup', 'variant_id' => '__new__', 'quantity' => 6, 'unit_cost' => 9000, 'new_name' => 'Sirup Mawar', 'new_unit_id' => $unitId, 'new_price' => 12000] + $extra;

        $this->post(route('purchasing.scan.create'), ['supplier_id' => $this->supplierId, 'items' => [$row(['new_category_id' => $categoryId, 'new_sku' => 'SRP-01', 'new_barcode' => '8991234567890'])]])->assertSessionHasNoErrors();

        $product = DB::table('products')->where('name', 'Sirup Mawar')->first();
        $this->assertSame($categoryId, $product->category_id);
        $this->assertSame('SRP-01', $product->sku);
        $this->assertTrue((bool) $product->track_batch);
        $this->assertSame(1, DB::table('product_barcodes')->where('barcode', '8991234567890')->count());

        $this->post(route('purchasing.scan.create'), ['supplier_id' => $this->supplierId, 'items' => [$row(['new_name' => 'Sirup Melon', 'new_sku' => 'SRP-01'])]])->assertSessionHasErrors('items');
        $this->post(route('purchasing.scan.create'), ['supplier_id' => $this->supplierId, 'items' => [$row(['new_name' => 'Sirup Melon', 'new_barcode' => '8991234567890'])]])->assertSessionHasErrors('items');
        $this->assertSame(1, DB::table('purchase_orders')->count());
        $this->assertNull(DB::table('products')->where('name', 'Sirup Melon')->first());
    }

    public function test_new_product_requires_name_unit_and_price(): void
    {
        $this->prepare();
        $this->post(route('purchasing.scan.create'), ['supplier_id' => $this->supplierId, 'items' => [['include' => 1, 'name' => 'x', 'variant_id' => '__new__', 'quantity' => 1, 'unit_cost' => 100]]])->assertSessionHasErrors('items');
        $this->assertSame(1, DB::table('products')->count());
    }

    public function test_supplier_price_history_ignores_drafts_and_flags_price_changes(): void
    {
        $this->prepare();
        $this->post(route('purchasing.store'), ['supplier_id' => $this->supplierId, 'items' => [['variant_id' => $this->variantId, 'quantity' => 1, 'unit_cost' => 5000]]])->assertSessionHasNoErrors();
        $this->assertCount(0, \App\Support\SupplierPrices::forVariants((string) DB::table('tenants')->value('id'), [$this->variantId]));

        $this->post(route('purchasing.scan.create'), ['supplier_id' => $this->supplierId, 'receive_now' => 1,
            'items' => [['include' => 1, 'name' => 'Teh', 'variant_id' => $this->variantId, 'quantity' => 10, 'unit_cost' => 6000]]])->assertSessionHasNoErrors();
        $history = \App\Support\SupplierPrices::forVariants((string) DB::table('tenants')->value('id'), [$this->variantId]);
        $this->assertCount(1, $history);
        $this->assertEquals(6000.0, $history[0]->last_cost);

        Http::fake(['api.anthropic.com/*' => Http::response($this->toolUse(['pemasok' => 'Agen Teh Sejahtera', 'item' => [['nama' => 'Teh Botol 450ml', 'jumlah' => 5, 'satuan' => 'pcs', 'harga_satuan' => 7200]]]))]);
        $this->post(route('purchasing.scan'), ['text' => 'nota']);
        $this->assertStringContainsString('naik 20%', session('purchase_scan')['lines'][0]['note']);

        $this->get(route('products.edit', DB::table('products')->value('id')))->assertOk()->assertSee('Harga beli per pemasok')->assertSee('Agen Teh Sejahtera');
    }

    public function test_small_price_change_has_no_note(): void
    {
        $this->assertNull(\App\Support\SupplierPrices::changeNote(6000.0, 6200.0));
        $this->assertNull(\App\Support\SupplierPrices::changeNote(null, 6200.0));
        $this->assertStringContainsString('turun 10%', (string) \App\Support\SupplierPrices::changeNote(6000.0, 5400.0));
    }

    public function test_review_without_scan_redirects_back(): void
    {
        $this->prepare();
        $this->get(route('purchasing.scan.review'))->assertRedirect(route('purchasing.index'));
    }
}
