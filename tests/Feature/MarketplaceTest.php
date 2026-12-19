<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MarketplaceTest extends TestCase
{
    use RefreshDatabase;

    private string $channelId;

    private function prepare(float $buffer = 2, float $markup = 10, float $commission = 5): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Online', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('products.store'), ['name' => 'Beras', 'sku' => 'BERAS', 'unit_id' => DB::table('units')->value('id'), 'price' => 100000, 'cost_price' => 60000, 'initial_stock' => 10])->assertRedirect(route('products.index'));
        $this->post(route('shifts.open'), ['opening_cash' => 100000])->assertRedirect(route('pos.index'));
        $this->post(route('marketplace.store'), ['key' => 'shopee', 'stock_buffer' => $buffer, 'price_markup_percent' => $markup, 'commission_percent' => $commission])->assertSessionHasNoErrors();
        $this->channelId = (string) DB::table('sales_channels')->value('id');
    }

    private function csv(string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('pesanan.csv', $content);
    }

    private function import(string $content)
    {
        return $this->post(route('marketplace.orders.import', $this->channelId), ['file' => $this->csv($content)]);
    }

    private function balance(string $code): float
    {
        $rows = DB::table('journal_lines')->join('chart_of_accounts', 'chart_of_accounts.id', '=', 'journal_lines.account_id')->where('chart_of_accounts.code', $code);

        return (float) (clone $rows)->sum('journal_lines.debit') - (float) (clone $rows)->sum('journal_lines.credit');
    }

    public function test_auto_map_and_export_apply_buffer_and_markup(): void
    {
        $this->prepare();
        $this->post(route('marketplace.auto-map', $this->channelId))->assertSessionHasNoErrors();
        $this->assertSame('BERAS', DB::table('channel_listings')->value('external_sku'));

        $response = $this->post(route('marketplace.export', $this->channelId));
        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('BERAS,,Beras,8,110000', $csv);
        $listing = DB::table('channel_listings')->first();
        $this->assertSame(8.0, (float) $listing->last_pushed_qty);
        $this->assertSame(110000.0, (float) $listing->last_pushed_price);
        $this->get(route('marketplace.show', $this->channelId))->assertOk()->assertSee('Sudah');
    }

    public function test_order_import_creates_channel_sale_with_receivable_and_is_idempotent(): void
    {
        $this->prepare();
        $csv = "order_id,sku,qty,price,buyer,tracking\nSP-1001,BERAS,2,110000,Budi,JNE123\n";
        $this->import($csv)->assertSessionHasNoErrors();
        $this->import($csv)->assertSessionHasNoErrors();

        $this->assertSame(1, DB::table('sales')->count());
        $sale = DB::table('sales')->first();
        $this->assertSame('shopee', $sale->channel);
        $this->assertSame(220000.0, (float) $sale->grand_total);
        $this->assertSame(1, DB::table('channel_orders')->count());
        $this->assertSame(11000.0, (float) DB::table('channel_orders')->value('platform_fee'));
        $this->assertSame(8.0, (float) DB::table('stock_balances')->value('quantity_on_hand'));
        $this->assertSame(220000.0, $this->balance('1200'));
    }

    public function test_marketplace_order_may_oversell_but_pos_cannot(): void
    {
        $this->prepare();
        $this->import("order_id,sku,qty,price\nSP-2,BERAS,12,100000\n")->assertSessionHasNoErrors();
        $this->assertSame(-2.0, (float) DB::table('stock_balances')->value('quantity_on_hand'));
        $variantId = (string) DB::table('product_variants')->value('id');
        $this->post(route('pos.checkout'), ['items' => [['variant_id' => $variantId, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 100000]], 'cash_received' => 100000])->assertSessionHasErrors('items');
    }

    public function test_unknown_sku_is_reported_and_creates_nothing(): void
    {
        $this->prepare();
        $this->import("order_id,sku,qty,price\nSP-3,TIDAKADA,1,5000\n")->assertSessionHasErrors('file');
        $this->assertSame(0, DB::table('sales')->count());
        $this->assertSame(0, DB::table('channel_orders')->count());
    }

    public function test_mapped_external_sku_is_used_to_resolve_orders(): void
    {
        $this->prepare();
        $this->post(route('marketplace.listings.store', $this->channelId), ['internal_sku' => 'BERAS', 'external_sku' => 'SHP-BERAS-5KG'])->assertSessionHasNoErrors();
        $this->import("order_id,sku,qty,price\nSP-4,SHP-BERAS-5KG,1,110000\n")->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('channel_orders')->count());
    }

    public function test_settlement_records_bank_fee_and_clears_receivable_once(): void
    {
        $this->prepare();
        $this->import("order_id,sku,qty,price\nSP-5,BERAS,1,100000\n")->assertSessionHasNoErrors();
        $orderId = (string) DB::table('channel_orders')->value('id');

        $this->post(route('marketplace.orders.settle', [$this->channelId, $orderId]), ['received' => 92000])->assertSessionHasNoErrors();
        $this->post(route('marketplace.orders.settle', [$this->channelId, $orderId]), ['received' => 92000])->assertSessionHasErrors('received');

        $this->assertSame(0.0, $this->balance('1200'));
        $this->assertSame(8000.0, $this->balance('6190'));
        $this->assertSame(100000.0, (float) DB::table('sales')->value('paid_total'));
        $this->assertSame(8000.0, (float) DB::table('channel_orders')->value('platform_fee'));
        $this->assertEqualsWithDelta((float) DB::table('journal_lines')->sum('debit'), (float) DB::table('journal_lines')->sum('credit'), 0.01);
    }

    public function test_settlement_rejects_amount_above_receivable_and_voided_orders(): void
    {
        $this->prepare();
        $this->import("order_id,sku,qty,price\nSP-6,BERAS,1,100000\nSP-7,BERAS,1,100000\n")->assertSessionHasNoErrors();
        $first = DB::table('channel_orders')->where('external_order_id', 'SP-6')->value('id');
        $second = DB::table('channel_orders')->where('external_order_id', 'SP-7')->first();

        $this->post(route('marketplace.orders.settle', [$this->channelId, $first]), ['received' => 100001])->assertSessionHasErrors('received');
        DB::table('sales')->where('id', $second->sale_id)->update(['status' => 'voided']);
        $this->post(route('marketplace.orders.settle', [$this->channelId, $second->id]), ['received' => 90000])->assertSessionHasErrors('received');
        $this->assertSame(0, DB::table('payments')->where('provider', 'shopee')->count());
    }

    public function test_channel_report_shows_fees_and_net_margin(): void
    {
        $this->prepare();
        $this->import("order_id,sku,qty,price\nSP-8,BERAS,1,100000\n")->assertSessionHasNoErrors();
        $orderId = (string) DB::table('channel_orders')->value('id');
        $this->post(route('marketplace.orders.settle', [$this->channelId, $orderId]), ['received' => 90000])->assertSessionHasNoErrors();

        $response = $this->get(route('marketplace.index'))->assertOk()->assertSee('Shopee');
        $response->assertSee('Rp 10.000')->assertSee('Rp 30.000');
    }

    public function test_cashier_cannot_open_marketplace(): void
    {
        $this->prepare();
        $this->post(route('staff.store'), [
            'name' => 'Kasir Uji', 'phone' => '081234567892', 'role' => 'cashier', 'password' => 'kasir12345', 'password_confirmation' => 'kasir12345',
        ])->assertSessionHasNoErrors();
        $this->post('/logout')->assertRedirect(route('login'));
        $this->post('/login', ['identity' => '081234567892', 'password' => 'kasir12345'])->assertRedirect(route('dashboard'));

        $this->get(route('marketplace.index'))->assertForbidden();
        $this->post(route('marketplace.auto-map', $this->channelId))->assertForbidden();
    }
}
