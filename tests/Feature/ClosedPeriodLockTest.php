<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClosedPeriodLockTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function setupTenantInOctober(): array
    {
        Carbon::setTestNow(Carbon::create(2026, 10, 15, 10, 0, 0, 'Asia/Jakarta'));

        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji',
            'business_name' => 'Warung Periode',
            'business_type' => 'grocery',
            'phone' => '081234567890',
            'password' => 'rahasia123',
            'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));

        $tenantId = (string) DB::table('tenants')->value('id');
        DB::table('tenants')->where('id', $tenantId)->update([
            'settings' => json_encode(['ppn_enabled' => true, 'ppn_rate' => 11, 'ppn_mode' => 'exclusive']),
        ]);

        $this->post(route('products.store'), [
            'name' => 'Beras 5kg',
            'unit_id' => DB::table('units')->value('id'),
            'price' => 70000,
            'cost_price' => 50000,
            'initial_stock' => 30,
        ])->assertSessionHasNoErrors();

        $variantId = (string) DB::table('product_variants')->value('id');
        $this->post(route('shifts.open'), ['opening_cash' => 200000])->assertRedirect(route('pos.index'));

        $this->post(route('purchasing.suppliers.store'), [
            'name' => 'CV Beras Jaya',
            'payment_terms_days' => 14,
        ])->assertRedirect();
        $supplierId = (string) DB::table('suppliers')->value('id');

        return [$tenantId, $variantId, $supplierId];
    }

    public function test_transactions_in_closed_period_are_rejected(): void
    {
        [$tenantId, $variantId, $supplierId] = $this->setupTenantInOctober();

        // Buat penjualan kena PPN di Oktober agar saldo Hutang PPN > 0.
        $this->post(route('pos.checkout'), [
            'items' => [['variant_id' => $variantId, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 77700]],
            'cash_received' => 80000,
        ])->assertSessionHasNoErrors();

        // Siapkan karyawan & aset sebelum tutup buku Oktober.
        $this->post(route('employees.store'), [
            'name' => 'Rina',
            'position' => 'Kasir',
            'base_salary' => 2500000,
            'fixed_allowance' => 0,
        ])->assertSessionHasNoErrors();

        $this->post(route('purchasing.store'), [
            'supplier_id' => $supplierId,
            'items' => [['variant_id' => $variantId, 'quantity' => 5, 'unit_cost' => 50000]],
        ])->assertRedirect();
        $poId = (string) DB::table('purchase_orders')->value('id');
        $poItemId = (string) DB::table('purchase_order_items')->value('id');
        $this->post(route('purchasing.approve', $poId))->assertRedirect();

        $this->post(route('stock-counts.store'), [
            'counted' => [$variantId => 28],
        ])->assertSessionHasNoErrors();
        $stockCountId = (string) DB::table('stock_counts')->value('id');

        // Pindah ke November dan tutup periode Oktober (2026-10).
        Carbon::setTestNow(Carbon::create(2026, 11, 15, 10, 0, 0, 'Asia/Jakarta'));
        $this->post(route('reports.periods.close'), ['period' => '2026-10'])->assertSessionHasNoErrors();

        $journalCountBefore = DB::table('journal_entries')->count();
        $closedDate = '2026-10-20';
        $cashAccountId = (string) DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->where('code', '1010')->value('id');
        $salesAccountId = (string) DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->where('code', '4010')->value('id');

        // 1. Beban backdated ke periode tertutup.
        $this->post(route('expenses.store'), [
            'category' => '6020',
            'amount' => 100000,
            'method' => 'cash',
            'spent_at' => $closedDate,
        ])->assertSessionHasErrors('period');
        $this->assertSame(0, DB::table('expenses')->count());

        // 2. Jurnal manual & impor CSV ke periode tertutup.
        $this->post(route('journals.store'), [
            'entry_date' => $closedDate,
            'description' => 'Jurnal Oktober telat',
            'lines' => [
                ['account_id' => $cashAccountId, 'debit' => 50000],
                ['account_id' => $salesAccountId, 'credit' => 50000],
            ],
        ])->assertSessionHasErrors('period');

        $csv = "tanggal,nomor_jurnal,keterangan,kode_akun,debit,kredit,memo\n"
            ."{$closedDate},OKT-1,Impor telat,1010,50000,0,\n"
            ."{$closedDate},OKT-1,Impor telat,4010,0,50000,\n";
        $this->post(route('journals.import.store'), [
            'file' => UploadedFile::fake()->createWithContent('closed.csv', $csv),
        ])->assertSessionHasErrors('file');

        // 3. Modal / prive & setoran PPN ke periode tertutup.
        $this->post(route('reports.equity.store'), [
            'kind' => 'capital',
            'method' => 'cash',
            'amount' => 1000000,
            'entry_date' => $closedDate,
        ])->assertSessionHasErrors('period');

        $this->post(route('reports.ppn.pay'), [
            'amount' => 1000,
            'method' => 'cash',
            'paid_on' => $closedDate,
        ])->assertSessionHasErrors('period');

        // 4. Perolehan aset & penyusutan pada periode tertutup.
        $this->post(route('assets.store'), [
            'name' => 'Timbangan',
            'category' => 'equipment',
            'purchase_date' => $closedDate,
            'purchase_cost' => 1200000,
            'useful_life_months' => 12,
            'funding' => 'cash',
        ])->assertSessionHasErrors('period');

        $this->post(route('assets.store'), [
            'name' => 'Etalase',
            'category' => 'furniture',
            'purchase_date' => '2026-09-20',
            'purchase_cost' => 1200000,
            'useful_life_months' => 12,
            'funding' => 'none',
        ])->assertRedirect();
        $this->post(route('assets.depreciation.store'), ['period' => '2026-10'])->assertSessionHasErrors('period');

        // 5. Posting payroll untuk periode tertutup.
        $this->post(route('payroll.store'), ['period' => '2026-10'])->assertSessionHasNoErrors();
        $payrollId = (string) DB::table('payroll_runs')->where('period_key', '2026-10')->value('id');
        $this->post(route('payroll.post', $payrollId))->assertSessionHasErrors('period');
        $this->assertSame('draft', DB::table('payroll_runs')->where('id', $payrollId)->value('status'));

        // 6. Transaksi POS, penerimaan pembelian, & persetujuan opname saat tanggal aktif berada di periode tertutup.
        Carbon::setTestNow(Carbon::create(2026, 10, 25, 10, 0, 0, 'Asia/Jakarta'));

        $this->post(route('pos.checkout'), [
            'items' => [['variant_id' => $variantId, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 77700]],
            'cash_received' => 80000,
        ])->assertSessionHasErrors('period');
        $this->assertSame(1, DB::table('sales')->count());

        $this->post(route('purchasing.receive', $poId), [
            'quantities' => [$poItemId => 2],
        ])->assertSessionHasErrors('period');
        $this->assertSame(0, DB::table('goods_receipts')->count());

        $this->post(route('stock-counts.approve', $stockCountId))->assertSessionHasErrors('period');
        $this->assertSame('submitted', DB::table('stock_counts')->where('id', $stockCountId)->value('status'));

        $this->assertSame($journalCountBefore, DB::table('journal_entries')->count());
    }

    public function test_void_and_replace_in_closed_period_are_rejected(): void
    {
        [$tenantId, $variantId] = $this->setupTenantInOctober();

        $this->post(route('pos.checkout'), [
            'items' => [['variant_id' => $variantId, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 155400]],
            'cash_received' => 160000,
        ])->assertSessionHasNoErrors();
        $octoberSaleId = (string) DB::table('sales')->value('id');
        $octoberSaleItemId = (string) DB::table('sale_items')->where('sale_id', $octoberSaleId)->value('id');

        $this->post(route('expenses.store'), [
            'category' => '6030',
            'amount' => 75000,
            'method' => 'cash',
            'spent_at' => '2026-10-15',
        ])->assertRedirect();
        $octoberExpenseId = (string) DB::table('expenses')->value('id');

        // Pindah ke November, buat transaksi November, lalu tutup periode Oktober.
        Carbon::setTestNow(Carbon::create(2026, 11, 15, 10, 0, 0, 'Asia/Jakarta'));

        $this->post(route('pos.checkout'), [
            'items' => [['variant_id' => $variantId, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 77700]],
            'cash_received' => 80000,
        ])->assertSessionHasNoErrors();
        $novemberSaleId = (string) DB::table('sales')->where('id', '!=', $octoberSaleId)->value('id');

        $this->post(route('reports.periods.close'), ['period' => '2026-10'])->assertSessionHasNoErrors();

        // Void penjualan Oktober, edit/replace penjualan Oktober, dan void beban Oktober harus ditolak.
        $this->post(route('sales.void', $octoberSaleId), [
            'reason' => 'Salah input Oktober',
        ])->assertSessionHasErrors('period');
        $this->assertSame('completed', DB::table('sales')->where('id', $octoberSaleId)->value('status'));

        $this->from(route('sales.show', $octoberSaleId))->put(route('sales.replace', $octoberSaleId), [
            'items' => [$octoberSaleItemId => ['sale_item_id' => $octoberSaleItemId, 'quantity' => 1]],
            'method' => 'cash',
            'cash_received' => 80000,
        ])->assertSessionHasErrors('period');
        $this->assertSame('completed', DB::table('sales')->where('id', $octoberSaleId)->value('status'));
        $this->assertSame(2, DB::table('sales')->count());

        $this->post(route('expenses.void', $octoberExpenseId), [
            'reason' => 'Batal beban Oktober',
        ])->assertSessionHasErrors('period');
        $this->assertSame('posted', DB::table('expenses')->where('id', $octoberExpenseId)->value('status'));

        // Void di bulan November yang masih terbuka tetap berjalan normal.
        $this->post(route('sales.void', $novemberSaleId), [
            'reason' => 'Batal penjualan November',
        ])->assertSessionHasNoErrors();
        $this->assertSame('voided', DB::table('sales')->where('id', $novemberSaleId)->value('status'));

        // Setelah periode Oktober dibuka kembali, void Oktober diizinkan.
        $this->post(route('reports.periods.reopen'), ['reason' => 'Koreksi tutup buku'])->assertSessionHasNoErrors();
        $this->post(route('sales.void', $octoberSaleId), [
            'reason' => 'Void setelah dibuka kembali',
        ])->assertSessionHasNoErrors();
        $this->post(route('expenses.void', $octoberExpenseId), [
            'reason' => 'Void beban setelah dibuka kembali',
        ])->assertSessionHasNoErrors();
        $this->assertSame('voided', DB::table('sales')->where('id', $octoberSaleId)->value('status'));
        $this->assertSame('voided', DB::table('expenses')->where('id', $octoberExpenseId)->value('status'));
    }

    public function test_sale_return_and_purchase_return_in_closed_period_are_rejected(): void
    {
        [$tenantId, $variantId, $supplierId] = $this->setupTenantInOctober();

        // Penjualan Oktober.
        $this->post(route('pos.checkout'), [
            'items' => [['variant_id' => $variantId, 'quantity' => 3]],
            'payments' => [['method' => 'cash', 'amount' => 233100]],
            'cash_received' => 240000,
        ])->assertSessionHasNoErrors();
        $octoberSaleId = (string) DB::table('sales')->value('id');
        $octoberSaleItemId = (string) DB::table('sale_items')->where('sale_id', $octoberSaleId)->value('id');

        // Pembelian & penerimaan Oktober.
        $this->post(route('purchasing.store'), [
            'supplier_id' => $supplierId,
            'items' => [['variant_id' => $variantId, 'quantity' => 6, 'unit_cost' => 50000]],
        ])->assertRedirect();
        $octoberPoId = (string) DB::table('purchase_orders')->value('id');
        $octoberPoItemId = (string) DB::table('purchase_order_items')->value('id');
        $this->post(route('purchasing.approve', $octoberPoId))->assertRedirect();
        $this->post(route('purchasing.receive', $octoberPoId), ['quantities' => [$octoberPoItemId => 6]])->assertRedirect();
        $octoberBillId = (string) DB::table('supplier_bills')->value('id');
        $octoberBillItemId = (string) DB::table('supplier_bill_items')->value('id');

        // Pindah ke November, buat transaksi & pembelian November, lalu tutup Oktober.
        Carbon::setTestNow(Carbon::create(2026, 11, 15, 10, 0, 0, 'Asia/Jakarta'));

        $this->post(route('pos.checkout'), [
            'items' => [['variant_id' => $variantId, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 155400]],
            'cash_received' => 160000,
        ])->assertSessionHasNoErrors();
        $novemberSaleId = (string) DB::table('sales')->where('id', '!=', $octoberSaleId)->value('id');
        $novemberSaleItemId = (string) DB::table('sale_items')->where('sale_id', $novemberSaleId)->value('id');

        $this->post(route('reports.periods.close'), ['period' => '2026-10'])->assertSessionHasNoErrors();

        $stockBefore = (float) DB::table('stock_balances')->value('quantity_on_hand');

        // Retur penjualan Oktober ditolak saat Oktober sudah ditutup.
        $this->post(route('sales.return.store', $octoberSaleId), [
            'reason' => 'Barang rusak Oktober',
            'refund_method' => 'cash',
            'items' => [$octoberSaleItemId => ['quantity' => 1, 'condition' => 'good']],
        ])->assertSessionHasErrors('period');
        $this->assertSame(0, DB::table('sale_returns')->count());
        $this->assertEquals(0.0, (float) DB::table('sales')->where('id', $octoberSaleId)->value('returned_total'));
        $this->assertSame($stockBefore, (float) DB::table('stock_balances')->value('quantity_on_hand'));

        // Retur pembelian atas tagihan Oktober ditolak saat Oktober sudah ditutup.
        $this->post(route('purchasing.return.store', $octoberBillId), [
            'quantities' => [$octoberBillItemId => 2],
            'reason' => 'Kemasan penyok Oktober',
        ])->assertSessionHasErrors('period');
        $this->assertSame(0, DB::table('purchase_returns')->count());
        $this->assertEquals(300000.0, (float) DB::table('supplier_bills')->where('id', $octoberBillId)->value('total'));
        $this->assertSame($stockBefore, (float) DB::table('stock_balances')->value('quantity_on_hand'));

        // Retur transaksi November (periode terbuka) tetap berhasil.
        $this->post(route('sales.return.store', $novemberSaleId), [
            'reason' => 'Retur bulan berjalan',
            'refund_method' => 'cash',
            'items' => [$novemberSaleItemId => ['quantity' => 1, 'condition' => 'good']],
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('sale_returns')->count());

        // Setelah Oktober dibuka kembali, retur penjualan & pembelian Oktober dapat diproses.
        $this->post(route('reports.periods.reopen'), ['reason' => 'Buka untuk retur Oktober'])->assertSessionHasNoErrors();

        $this->post(route('sales.return.store', $octoberSaleId), [
            'reason' => 'Retur Oktober setelah dibuka',
            'refund_method' => 'cash',
            'items' => [$octoberSaleItemId => ['quantity' => 1, 'condition' => 'good']],
        ])->assertSessionHasNoErrors();

        $this->post(route('purchasing.return.store', $octoberBillId), [
            'quantities' => [$octoberBillItemId => 2],
            'reason' => 'Retur beli setelah dibuka',
        ])->assertSessionHasNoErrors();

        $this->assertSame(2, DB::table('sale_returns')->count());
        $this->assertSame(1, DB::table('purchase_returns')->count());
    }

    public function test_receivable_and_payable_settlement_in_open_month_allowed_but_blocked_in_closed_month(): void
    {
        [$tenantId, $variantId, $supplierId] = $this->setupTenantInOctober();

        $this->post(route('customers.store'), ['name' => 'Pelanggan Kasbon'])->assertSessionHasNoErrors();
        $customerId = (string) DB::table('customers')->value('id');

        $this->post(route('pos.checkout'), [
            'customer_id' => $customerId,
            'items' => [['variant_id' => $variantId, 'quantity' => 1]],
            'payments' => [['method' => 'credit', 'amount' => 77700]],
        ])->assertSessionHasNoErrors();
        $saleId = (string) DB::table('sales')->value('id');

        $this->post(route('purchasing.store'), [
            'supplier_id' => $supplierId,
            'items' => [['variant_id' => $variantId, 'quantity' => 4, 'unit_cost' => 50000]],
        ])->assertRedirect();
        $poId = (string) DB::table('purchase_orders')->value('id');
        $poItemId = (string) DB::table('purchase_order_items')->value('id');
        $this->post(route('purchasing.approve', $poId))->assertRedirect();
        $this->post(route('purchasing.receive', $poId), ['quantities' => [$poItemId => 4]])->assertRedirect();
        $billId = (string) DB::table('supplier_bills')->value('id');

        Carbon::setTestNow(Carbon::create(2026, 11, 15, 10, 0, 0, 'Asia/Jakarta'));
        $this->post(route('reports.periods.close'), ['period' => '2026-10'])->assertSessionHasNoErrors();

        // Pelunasan pada tanggal aktif di periode tertutup harus ditolak.
        Carbon::setTestNow(Carbon::create(2026, 10, 28, 10, 0, 0, 'Asia/Jakarta'));
        $this->post(route('sales.payments.store', $saleId), [
            'method' => 'cash',
            'amount' => 27700,
        ])->assertSessionHasErrors('period');
        $this->post(route('purchasing.pay', $billId), [
            'method' => 'cash',
            'amount' => 50000,
        ])->assertSessionHasErrors('period');

        // Pelunasan di bulan November yang terbuka (meski faktur asal Oktober) tetap diperbolehkan.
        Carbon::setTestNow(Carbon::create(2026, 11, 15, 10, 0, 0, 'Asia/Jakarta'));
        $this->post(route('sales.payments.store', $saleId), [
            'method' => 'cash',
            'amount' => 27700,
        ])->assertSessionHasNoErrors();
        $this->post(route('purchasing.pay', $billId), [
            'method' => 'cash',
            'amount' => 50000,
        ])->assertSessionHasNoErrors();
    }
}
