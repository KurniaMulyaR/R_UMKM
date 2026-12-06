<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class EndToEndTwentySalesReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private string $tenantId;

    private string $variantId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Uji', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));

        $this->tenantId = (string) DB::table('tenants')->value('id');
        $this->post(route('products.store'), [
            'name' => 'Barang Simulasi', 'unit_id' => DB::table('units')->value('id'),
            'price' => 10000, 'cost_price' => 4000, 'initial_stock' => 100,
        ])->assertSessionHasNoErrors();
        $this->variantId = (string) DB::table('product_variants')->value('id');
        $this->post(route('shifts.open'), ['opening_cash' => 100000])->assertRedirect(route('pos.index'));
    }

    private function setTaxMode(?string $mode): void
    {
        DB::table('tenants')->where('id', $this->tenantId)->update([
            'settings' => json_encode($mode ? ['ppn_enabled' => true, 'ppn_rate' => 11, 'ppn_mode' => $mode] : ['ppn_enabled' => false]),
        ]);
    }

    private function checkout(?string $mode): string
    {
        $this->setTaxMode($mode);
        $total = $mode === 'exclusive' ? 11100 : 10000;
        $clientTransactionId = (string) Str::uuid();
        $this->post(route('pos.checkout'), [
            'client_transaction_id' => $clientTransactionId,
            'items' => [['variant_id' => $this->variantId, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => $total]], 'cash_received' => 50000,
        ])->assertSessionHasNoErrors();

        return (string) DB::table('sales')->where('tenant_id', $this->tenantId)
            ->where('client_transaction_id', $clientTransactionId)->value('id');
    }

    private function accountBalance(string $code): float
    {
        return round((float) DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('chart_of_accounts', 'chart_of_accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.tenant_id', $this->tenantId)->where('chart_of_accounts.code', $code)
            ->whereIn('journal_entries.status', ['posted', 'reversed'])
            ->sum(DB::raw('journal_lines.debit - journal_lines.credit')), 2);
    }

    public function test_twenty_mixed_sales_reconcile_stock_journals_tax_and_cash_shift(): void
    {
        $taxModes = [null, 'exclusive', 'inclusive'];

        for ($index = 1; $index <= 20; $index++) {
            $mode = $taxModes[($index - 1) % count($taxModes)];
            $saleId = $this->checkout($mode);
            $this->assertNotEmpty($saleId, "Transaksi {$index} harus tersimpan.");

            if ($index <= 4) {
                $this->post(route('sales.void', $saleId), ['reason' => 'Uji pembatalan transaksi'])->assertSessionHasNoErrors();

                continue;
            }

            if ($index <= 8) {
                $itemId = DB::table('sale_items')->where('sale_id', $saleId)->value('id');
                $this->post(route('sales.return.store', $saleId), [
                    'reason' => 'Uji retur barang', 'refund_method' => 'cash',
                    'items' => [$itemId => ['quantity' => 1, 'condition' => 'good']],
                ])->assertSessionHasNoErrors();

                continue;
            }

            if ($index <= 12) {
                $this->setTaxMode($mode);
                $itemId = DB::table('sale_items')->where('sale_id', $saleId)->value('id');
                $replacementTotal = $mode === 'exclusive' ? 22200 : 20000;
                $response = $this->from(route('sales.show', $saleId))->put(route('sales.replace', $saleId), [
                    'items' => [$itemId => ['sale_item_id' => $itemId, 'quantity' => 2]],
                    'method' => 'cash', 'cash_received' => 30000,
                ])->assertSessionHasNoErrors();
                $replacementId = $response->getSession()->get('receipt_sale_id');
                $this->assertNotEmpty($replacementId, "Transaksi {$index} harus memiliki transaksi pengganti.");
                $this->assertEquals($replacementTotal, (float) DB::table('sales')->where('id', $replacementId)->value('grand_total'));
            }
        }

        $this->assertSame(24, DB::table('sales')->where('tenant_id', $this->tenantId)->count());
        $this->assertSame(8, DB::table('sales')->where('tenant_id', $this->tenantId)->where('status', 'voided')->count());
        $this->assertSame(16, DB::table('sales')->where('tenant_id', $this->tenantId)->where('status', 'completed')->count());
        $this->assertSame(4, DB::table('sale_returns')->where('tenant_id', $this->tenantId)->count());
        $this->assertTrue(DB::table('sales')->where('tenant_id', $this->tenantId)->where('tax_mode', 'exclusive')->exists());
        $this->assertTrue(DB::table('sales')->where('tenant_id', $this->tenantId)->where('tax_mode', 'inclusive')->exists());

        $stock = DB::table('stock_balances')->where('tenant_id', $this->tenantId)->where('product_variant_id', $this->variantId)->first();
        $this->assertEquals(84, (float) $stock->quantity_on_hand);
        $this->assertEquals(336000, (float) $stock->inventory_value);
        $this->assertEquals(336000, $this->accountBalance('1100'), 'Nilai persediaan di buku besar harus sama dengan kartu stok.');
        $this->assertEquals(64000, $this->accountBalance('5010'), 'HPP bersih harus sesuai dengan jumlah stok yang keluar.');

        $completedSales = DB::table('sales')->where('tenant_id', $this->tenantId)->where('status', 'completed')->get();
        $returns = DB::table('sale_returns')->where('tenant_id', $this->tenantId)->get();
        $expectedNetRevenue = round($completedSales->sum(fn ($sale) => (float) $sale->grand_total - (float) $sale->tax_total)
            - $returns->sum(fn ($return) => (float) $return->refund_total - (float) $return->tax_total), 2);
        $expectedTaxLiability = round($completedSales->sum(fn ($sale) => (float) $sale->tax_total)
            - $returns->sum(fn ($return) => (float) $return->tax_total), 2);
        $this->assertEquals(-$expectedNetRevenue, $this->accountBalance('4010'), 'Pendapatan bersih harus sama dengan transaksi aktif setelah retur.');
        $this->assertEquals(-$expectedTaxLiability, $this->accountBalance('2030'), 'Utang PPN harus sama dengan PPN bersih transaksi aktif.');

        $unbalancedEntries = DB::table('journal_entries')->leftJoin('journal_lines', 'journal_lines.journal_entry_id', '=', 'journal_entries.id')
            ->where('journal_entries.tenant_id', $this->tenantId)->whereIn('journal_entries.status', ['posted', 'reversed'])
            ->groupBy('journal_entries.id')->havingRaw('ABS(COALESCE(SUM(journal_lines.debit), 0) - COALESCE(SUM(journal_lines.credit), 0)) > 0.01')->count();
        $this->assertSame(0, $unbalancedEntries, 'Setiap jurnal posted/reversed harus seimbang.');

        $shift = DB::table('cash_shifts')->where('tenant_id', $this->tenantId)->first();
        $cashSales = DB::table('payments')->join('payment_allocations', 'payment_allocations.payment_id', '=', 'payments.id')
            ->join('sales', 'sales.id', '=', 'payment_allocations.sale_id')->where('payments.cash_shift_id', $shift->id)
            ->where('payments.method', 'cash')->where('payments.status', 'confirmed')->where('sales.status', 'completed')
            ->sum('payment_allocations.amount');
        $cashRefunds = (float) DB::table('sale_returns')->where('tenant_id', $this->tenantId)->where('cash_shift_id', $shift->id)->sum('cash_refund_amount');
        $expectedCash = round(100000 + (float) $cashSales - $cashRefunds, 2);
        $this->assertEquals($expectedCash - 100000, $this->accountBalance('1010'), 'Saldo akun kas harus sama dengan arus kas transaksi setelah void dan retur.');

        $this->post(route('shifts.close'), ['counted_cash' => $expectedCash, 'close_note' => 'Rekonsiliasi 20 transaksi'])->assertSessionHasNoErrors();
        $closedShift = DB::table('cash_shifts')->where('id', $shift->id)->first();
        $this->assertSame('closed', $closedShift->status);
        $this->assertEquals($expectedCash, (float) $closedShift->expected_cash);
        $this->assertEquals(0, (float) $closedShift->cash_difference);
    }
}
