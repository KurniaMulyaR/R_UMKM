<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DataTransferTest extends TestCase
{
    use RefreshDatabase;

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Impor', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
    }

    private function csv(string $content, string $name = 'data.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    private function batchId(): string
    {
        return (string) DB::table('import_batches')->orderByDesc('created_at')->value('id');
    }

    public function test_preview_saves_nothing_until_approved(): void
    {
        $this->prepare();
        $csv = "nama,sku,kategori,satuan,harga_jual,harga_beli,stok_awal\nKopi Susu,KOPI-1,Minuman,pcs,12000,7000,10\n";
        $this->post(route('data-transfer.upload', 'products'), ['file' => $this->csv($csv)])->assertRedirect();

        $this->assertSame(0, DB::table('products')->where('sku', 'KOPI-1')->count());
        $this->assertSame(1, (int) DB::table('import_batches')->value('valid_rows'));
        $this->get(route('data-transfer.preview', $this->batchId()))->assertOk()->assertSee('Kopi Susu');
    }

    public function test_approve_imports_valid_rows_with_stock_and_opening_journal_and_skips_errors(): void
    {
        $this->prepare();
        $csv = "nama,sku,kategori,satuan,harga_jual,harga_beli,stok_awal\nKopi Susu,KOPI-1,Minuman,pcs,12.000,7000,10\n,KOSONG,Minuman,pcs,1000,500,1\nTeh,KOPI-1,Minuman,pcs,5000,3000,1\n";
        $this->post(route('data-transfer.upload', 'products'), ['file' => $this->csv($csv)]);
        $id = $this->batchId();
        $this->assertSame(1, (int) DB::table('import_batches')->value('valid_rows'));
        $this->assertSame(2, (int) DB::table('import_batches')->value('error_rows'));

        $this->post(route('data-transfer.approve', $id))->assertRedirect(route('data-transfer.preview', $id));

        $this->assertSame(1, DB::table('products')->count());
        $variantId = DB::table('product_variants')->value('id');
        $this->assertEquals(10, DB::table('stock_balances')->where('product_variant_id', $variantId)->value('quantity_on_hand'));
        $this->assertEquals(12000, DB::table('product_prices')->where('product_variant_id', $variantId)->value('price'));
        $this->assertEquals(70000, DB::table('journal_lines')->sum('debit'));
        $this->assertSame('completed', DB::table('import_batches')->where('id', $id)->value('status'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'import.completed')->count());
        $this->assertSame(1, DB::table('product_categories')->where('name', 'Minuman')->count());
    }

    public function test_approve_twice_does_not_duplicate(): void
    {
        $this->prepare();
        $this->post(route('data-transfer.upload', 'products'), ['file' => $this->csv("nama,sku,satuan,harga_jual\nKopi,K1,pcs,1000\n")]);
        $id = $this->batchId();
        $this->post(route('data-transfer.approve', $id));
        $this->post(route('data-transfer.approve', $id))->assertNotFound();
        $this->assertSame(1, DB::table('products')->count());
    }

    public function test_cancel_saves_nothing(): void
    {
        $this->prepare();
        $this->post(route('data-transfer.upload', 'products'), ['file' => $this->csv("nama,sku,satuan,harga_jual\nKopi,K1,pcs,1000\n")]);
        $id = $this->batchId();
        $this->post(route('data-transfer.cancel', $id))->assertRedirect(route('data-transfer.index'));
        $this->assertSame(0, DB::table('products')->count());
        $this->assertSame('cancelled', DB::table('import_batches')->where('id', $id)->value('status'));
    }

    public function test_existing_sku_in_database_is_rejected(): void
    {
        $this->prepare();
        $this->post(route('products.store'), ['name' => 'Ada', 'sku' => 'ADA-1', 'unit_id' => DB::table('units')->value('id'), 'price' => 1000, 'cost_price' => 500, 'initial_stock' => 0]);
        $this->post(route('data-transfer.upload', 'products'), ['file' => $this->csv("nama,sku,satuan,harga_jual\nBaru,ADA-1,pcs,1000\n")]);
        $this->assertSame(1, (int) DB::table('import_batches')->value('error_rows'));
        $this->post(route('data-transfer.approve', $this->batchId()))->assertSessionHasErrors('import');
        $this->assertSame(1, DB::table('products')->count());
    }

    public function test_customer_import_with_semicolon_and_duplicate_phone(): void
    {
        $this->prepare();
        $csv = "nama;hp;email\nBudi;081300000001;b@x.id\nSiti;081300000001;\nAni;081300000002;\n";
        $this->post(route('data-transfer.upload', 'customers'), ['file' => $this->csv($csv)]);
        $this->assertSame(2, (int) DB::table('import_batches')->value('valid_rows'));
        $this->post(route('data-transfer.approve', $this->batchId()));
        $this->assertSame(2, DB::table('customers')->count());
    }

    public function test_exports_work_and_guard_against_formula_injection(): void
    {
        $this->prepare();
        DB::table('customers')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'tenant_id' => DB::table('tenants')->value('id'), 'name' => '=HYPERLINK("x")', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $customers = $this->get(route('data-transfer.export.customers'));
        $customers->assertOk();
        $this->assertStringContainsString("'=HYPERLINK", $customers->streamedContent());

        $this->get(route('data-transfer.export.products'))->assertOk();
        $this->get(route('data-transfer.export.sales', ['from' => '2026-01-01', 'to' => '2026-12-31']))->assertOk();
        $this->get(route('reports.profit-loss', ['format' => 'csv']))->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->get(route('reports.balance-sheet', ['format' => 'csv']))->assertOk();
        $this->get(route('customers.aging', ['format' => 'csv']))->assertOk();
        $this->get(route('purchasing.aging', ['format' => 'csv']))->assertOk();
    }

    public function test_template_download_and_non_csv_upload_rejected(): void
    {
        $this->prepare();
        $this->get(route('data-transfer.template', 'products'))->assertOk();
        $this->post(route('data-transfer.upload', 'products'), ['file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])->assertSessionHasErrors('file');
        $this->get(route('data-transfer.template', 'unknown'))->assertNotFound();
    }
}
