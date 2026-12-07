<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class QuotationTest extends TestCase
{
    use RefreshDatabase;

    private string $variantId;

    private function prepare(bool $withShift = true): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Penawaran', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('products.store'), ['name' => 'Semen', 'sku' => 'SEMEN', 'unit_id' => DB::table('units')->value('id'), 'price' => 60000, 'cost_price' => 45000, 'initial_stock' => 20])->assertRedirect(route('products.index'));
        $this->variantId = (string) DB::table('product_variants')->where('sku', 'SEMEN')->value('id');
        if ($withShift) {
            $this->post(route('shifts.open'), ['opening_cash' => 100000])->assertRedirect(route('pos.index'));
        }
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'customer_name' => 'CV Bangun Jaya', 'quotation_date' => now()->format('Y-m-d'), 'valid_until' => now()->addDays(14)->format('Y-m-d'),
            'discount_total' => 10000, 'lines' => [['variant_id' => $this->variantId, 'quantity' => 5, 'unit_price' => 55000]],
        ];
    }

    private function createQuotation(array $overrides = []): string
    {
        $this->post(route('quotations.store'), $this->payload($overrides))->assertSessionHasNoErrors();

        return (string) DB::table('quotations')->orderByDesc('created_at')->value('id');
    }

    private function onHand(): float
    {
        return (float) DB::table('stock_balances')->where('product_variant_id', $this->variantId)->value('quantity_on_hand');
    }

    public function test_quotation_is_numbered_totalled_and_does_not_touch_stock(): void
    {
        $this->prepare();
        $id = $this->createQuotation();

        $quotation = DB::table('quotations')->where('id', $id)->first();
        $this->assertStringStartsWith('QUO/', $quotation->quotation_number);
        $this->assertEquals(275000, (float) $quotation->subtotal);
        $this->assertEquals(265000, (float) $quotation->grand_total);
        $this->assertEquals('draft', $quotation->status);
        $this->assertEquals(20, $this->onHand());
        $this->assertSame(0, DB::table('sales')->count());
        $this->get(route('quotations.show', $id))->assertOk()->assertSee($quotation->quotation_number);
        $this->get(route('quotations.print', $id))->assertOk()->assertSee('PENAWARAN HARGA')->assertSee('CV Bangun Jaya');
    }

    public function test_discount_cannot_exceed_subtotal(): void
    {
        $this->prepare();
        $this->post(route('quotations.store'), $this->payload(['discount_total' => 999999]))->assertSessionHasErrors('discount_total');
        $this->assertSame(0, DB::table('quotations')->count());
    }

    public function test_only_draft_and_sent_quotations_can_be_edited_and_status_follows_transitions(): void
    {
        $this->prepare();
        $id = $this->createQuotation();

        $this->put(route('quotations.update', $id), $this->payload(['lines' => [['variant_id' => $this->variantId, 'quantity' => 2, 'unit_price' => 50000]], 'discount_total' => 0]))->assertSessionHasNoErrors();
        $this->assertEquals(100000, (float) DB::table('quotations')->where('id', $id)->value('grand_total'));
        $this->assertSame(1, DB::table('quotation_items')->where('quotation_id', $id)->count());

        $this->post(route('quotations.transition', $id), ['status' => 'accepted'])->assertStatus(422);
        $this->post(route('quotations.transition', $id), ['status' => 'sent'])->assertSessionHasNoErrors();
        $this->post(route('quotations.transition', $id), ['status' => 'accepted'])->assertSessionHasNoErrors();
        $this->put(route('quotations.update', $id), $this->payload())->assertStatus(422);
        $this->post(route('quotations.transition', $id), ['status' => 'rejected'])->assertSessionHasErrors('reason');
        $this->post(route('quotations.transition', $id), ['status' => 'rejected', 'reason' => 'Harga kemahalan'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', DB::table('quotations')->where('id', $id)->value('status'));
    }

    public function test_converting_creates_a_credit_sale_at_quoted_prices_and_deducts_stock(): void
    {
        $this->prepare();
        $this->post(route('customers.store'), ['name' => 'CV Bangun Jaya']);
        $customerId = (string) DB::table('customers')->value('id');
        $id = $this->createQuotation(['customer_id' => $customerId]);

        $this->post(route('quotations.convert', $id))->assertSessionHasNoErrors()->assertRedirect();

        $quotation = DB::table('quotations')->where('id', $id)->first();
        $this->assertSame('converted', $quotation->status);
        $sale = DB::table('sales')->where('id', $quotation->converted_sale_id)->first();
        $this->assertNotNull($sale);
        $this->assertEquals(265000, (float) $sale->grand_total);
        $this->assertEquals($customerId, $sale->customer_id);
        $this->assertEquals(0, (float) $sale->paid_total);
        $this->assertEquals(55000, (float) DB::table('sale_items')->where('sale_id', $sale->id)->value('unit_price'));
        $this->assertEquals(15, $this->onHand());

        $this->post(route('quotations.convert', $id))->assertRedirect();
        $this->assertSame(1, DB::table('sales')->count());
        $this->assertEquals(15, $this->onHand());
    }

    public function test_converting_without_a_registered_customer_requires_choosing_one(): void
    {
        $this->prepare();
        $id = $this->createQuotation();

        $this->post(route('quotations.convert', $id))->assertSessionHasErrors('customer_id');
        $this->assertSame(0, DB::table('sales')->count());

        $this->post(route('customers.store'), ['name' => 'Pak Haji']);
        $this->post(route('quotations.convert', $id), ['customer_id' => DB::table('customers')->value('id')])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('sales')->count());
    }

    public function test_expired_quotation_cannot_convert_until_extended(): void
    {
        $this->prepare();
        $this->post(route('customers.store'), ['name' => 'Bu Rina']);
        $id = $this->createQuotation(['customer_id' => DB::table('customers')->value('id')]);
        DB::table('quotations')->where('id', $id)->update(['valid_until' => now()->subDays(2)->format('Y-m-d')]);

        $this->post(route('quotations.convert', $id))->assertSessionHasErrors('valid_until');
        $this->assertSame(0, DB::table('sales')->count());

        $this->post(route('quotations.extend', $id), ['valid_until' => now()->addDays(5)->format('Y-m-d')])->assertSessionHasNoErrors();
        $this->post(route('quotations.convert', $id))->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('sales')->count());
    }

    public function test_conversion_without_open_shift_fails_and_leaves_quotation_open(): void
    {
        $this->prepare(false);
        $this->post(route('customers.store'), ['name' => 'Bu Rina']);
        $id = $this->createQuotation(['customer_id' => DB::table('customers')->value('id')]);

        $this->post(route('quotations.convert', $id))->assertSessionHasErrors('shift');
        $this->assertSame('draft', DB::table('quotations')->where('id', $id)->value('status'));
        $this->assertSame(0, DB::table('sales')->count());
        $this->assertEquals(20, $this->onHand());
    }

    public function test_cashier_cannot_use_quotations_or_return_notes(): void
    {
        $this->prepare();
        $id = $this->createQuotation();
        $this->post(route('staff.store'), ['name' => 'Kasir Uji', 'phone' => '081234567892', 'role' => 'cashier', 'password' => 'kasir12345', 'password_confirmation' => 'kasir12345'])->assertSessionHasNoErrors();
        $this->post('/logout');
        $this->post('/login', ['identity' => '081234567892', 'password' => 'kasir12345'])->assertRedirect(route('dashboard'));

        $this->get(route('quotations.index'))->assertForbidden();
        $this->get(route('quotations.show', $id))->assertForbidden();
        $this->post(route('quotations.convert', $id))->assertForbidden();
        $this->get(route('documents.purchase-return', (string) Str::uuid()))->assertForbidden();
        $this->assertSame('draft', DB::table('quotations')->where('id', $id)->value('status'));
    }

    public function test_unknown_quotation_is_not_found(): void
    {
        $this->prepare();
        $this->get(route('quotations.show', (string) Str::uuid()))->assertNotFound();
        $this->post(route('quotations.convert', (string) Str::uuid()))->assertNotFound();
    }

    public function test_sale_return_and_purchase_return_notes_render(): void
    {
        $this->prepare();
        $this->postJson(route('pos.checkout'), [
            'client_transaction_id' => (string) Str::uuid(), 'items' => [['variant_id' => $this->variantId, 'quantity' => 3]],
            'cash_received' => 180000, 'payments' => [['method' => 'cash', 'amount' => 180000]],
        ])->assertCreated();
        $saleId = (string) DB::table('sales')->value('id');
        $itemId = (string) DB::table('sale_items')->where('sale_id', $saleId)->value('id');
        $this->post(route('sales.return.store', $saleId), ['reason' => 'Kemasan sobek', 'refund_method' => 'cash', 'items' => [$itemId => ['quantity' => 1, 'condition' => 'good']]])->assertSessionHasNoErrors();
        $returnId = (string) DB::table('sale_returns')->value('id');

        $this->get(route('documents.sale-return', [$saleId, $returnId]))->assertOk()->assertSee('NOTA RETUR')->assertSee('Kemasan sobek')->assertSee('Semen');
        $this->get(route('sales.return.create', $saleId))->assertOk()->assertSee('Cetak nota retur');
        $this->get(route('documents.sale-return', [$saleId, (string) Str::uuid()]))->assertNotFound();

        $this->post(route('purchasing.suppliers.store'), ['name' => 'CV Sumber Rejeki', 'payment_terms_days' => 14]);
        $this->post(route('purchasing.store'), ['supplier_id' => DB::table('suppliers')->value('id'), 'items' => [['variant_id' => $this->variantId, 'quantity' => 10, 'unit_cost' => 12000]]]);
        $order = DB::table('purchase_orders')->first();
        $this->post(route('purchasing.approve', $order->id));
        $this->post(route('purchasing.receive', $order->id), ['quantities' => [DB::table('purchase_order_items')->value('id') => 10]]);
        $bill = DB::table('supplier_bills')->first();
        $billItem = DB::table('supplier_bill_items')->first();
        $this->post(route('purchasing.return.store', $bill->id), ['quantities' => [$billItem->id => 2], 'reason' => 'Barang cacat'])->assertRedirect();
        $purchaseReturnId = (string) DB::table('purchase_returns')->value('id');

        $this->get(route('documents.purchase-return', $purchaseReturnId))->assertOk()->assertSee('RETUR PEMBELIAN')->assertSee('CV Sumber Rejeki')->assertSee('Barang cacat');
    }
}
