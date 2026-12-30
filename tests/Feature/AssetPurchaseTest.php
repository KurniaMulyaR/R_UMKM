<?php

namespace Tests\Feature;

use App\Support\AssetDepreciation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AssetPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Uji', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('purchasing.suppliers.store'), ['name' => 'CV Sumber Rejeki', 'payment_terms_days' => 14])->assertRedirect();
    }

    private function orderWithAssetLine(float $unitCost = 3000000, int $quantity = 2): object
    {
        $this->prepare();
        $this->post(route('purchasing.store'), [
            'supplier_id' => DB::table('suppliers')->value('id'),
            'items' => [['asset' => 1, 'name' => 'Freezer 2 Pintu', 'asset_category' => 'equipment', 'useful_life_months' => 60, 'quantity' => $quantity, 'unit_cost' => $unitCost]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('purchase_orders')->first();
        $this->post(route('purchasing.approve', $order->id))->assertRedirect();

        return $order;
    }

    private function accountBalance(string $code): float
    {
        return (float) DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('chart_of_accounts', 'chart_of_accounts.id', '=', 'journal_lines.account_id')
            ->where('chart_of_accounts.code', $code)->whereIn('journal_entries.status', ['posted', 'reversed'])
            ->sum(DB::raw('journal_lines.debit - journal_lines.credit'));
    }

    public function test_receiving_asset_line_creates_one_asset_per_unit_with_balanced_journal(): void
    {
        $order = $this->orderWithAssetLine();
        $item = DB::table('purchase_order_items')->first();
        $this->assertSame('asset', $item->line_type);
        $this->assertNull($item->product_variant_id);

        $this->post(route('purchasing.receive', $order->id), ['quantities' => [$item->id => 2]])->assertRedirect(route('purchasing.index'));

        $this->assertSame(2, DB::table('business_assets')->count());
        $asset = DB::table('business_assets')->first();
        $this->assertEquals(3000000.0, (float) $asset->purchase_cost);
        $this->assertSame('equipment', $asset->category);
        $this->assertSame(60, (int) $asset->useful_life_months);
        $this->assertNotNull($asset->acquisition_journal_entry_id);
        $this->assertEquals(0, DB::table('stock_movements')->count());
        $this->assertEquals(6000000.0, $this->accountBalance('1500'));
        $this->assertEquals(-6000000.0, $this->accountBalance('2010'));
        $this->assertEquals(0.0, $this->accountBalance('1100'));
    }

    public function test_asset_quantity_must_be_whole_units(): void
    {
        $order = $this->orderWithAssetLine();
        $item = DB::table('purchase_order_items')->first();

        $this->post(route('purchasing.receive', $order->id), ['quantities' => [$item->id => 1.5]])->assertSessionHasErrors();
        $this->assertSame(0, DB::table('business_assets')->count());
    }

    public function test_line_below_capitalization_threshold_becomes_expense_not_asset(): void
    {
        $this->prepare();
        $this->post(route('assets.settings.save'), ['capitalization_threshold' => 5000000])->assertRedirect();
        $this->post(route('purchasing.store'), [
            'supplier_id' => DB::table('suppliers')->value('id'),
            'items' => [['asset' => 1, 'name' => 'Rak Kecil', 'asset_category' => 'equipment', 'useful_life_months' => 48, 'quantity' => 2, 'unit_cost' => 1000000]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('purchase_orders')->first();
        $this->post(route('purchasing.approve', $order->id))->assertRedirect();
        $item = DB::table('purchase_order_items')->first();

        $this->post(route('purchasing.receive', $order->id), ['quantities' => [$item->id => 2]])->assertRedirect();

        $this->assertSame(0, DB::table('business_assets')->count());
        $this->assertEquals(2000000.0, $this->accountBalance('6060'));
        $this->assertEquals(0.0, $this->accountBalance('1500'));
        $this->assertEquals(-2000000.0, $this->accountBalance('2010'));
    }

    public function test_manual_asset_below_threshold_is_rejected(): void
    {
        $this->prepare();
        $this->post(route('assets.settings.save'), ['capitalization_threshold' => 5000000])->assertRedirect();

        $this->post(route('assets.store'), [
            'name' => 'Kipas', 'category' => 'equipment', 'purchase_date' => now()->toDateString(),
            'purchase_cost' => 750000, 'useful_life_months' => 48, 'salvage_value' => 0, 'funding' => 'none',
        ])->assertSessionHasErrors('purchase_cost');
        $this->assertSame(0, DB::table('business_assets')->count());
    }

    public function test_declining_balance_is_stored_and_rejected_for_buildings(): void
    {
        $this->prepare();
        $base = ['name' => 'Mesin Giling', 'category' => 'equipment', 'purchase_date' => now()->toDateString(), 'purchase_cost' => 12000000, 'useful_life_months' => 60, 'salvage_value' => 0, 'funding' => 'none'];

        $this->post(route('assets.store'), $base + ['fiscal_group' => 'group2', 'depreciation_method' => 'declining_balance'])->assertSessionHasNoErrors();
        $this->assertSame('declining_balance', DB::table('business_assets')->value('depreciation_method'));
        $this->assertSame('group2', DB::table('business_assets')->value('fiscal_group'));

        $this->post(route('assets.store'), ['name' => 'Ruko'] + $base + ['fiscal_group' => 'building', 'depreciation_method' => 'declining_balance'])->assertSessionHasErrors();
        $this->assertSame(1, DB::table('business_assets')->count());
    }

    public function test_asset_lines_are_excluded_from_purchase_return_list(): void
    {
        $order = $this->orderWithAssetLine();
        $item = DB::table('purchase_order_items')->first();
        $this->post(route('purchasing.receive', $order->id), ['quantities' => [$item->id => 2]])->assertRedirect();
        $billId = DB::table('supplier_bills')->where('purchase_order_id', $order->id)->value('id');

        $this->assertNotNull($billId);
        $this->get(route('purchasing.return.create', $billId))->assertOk()->assertDontSee('Freezer 2 Pintu');
    }

    public function test_declining_balance_monthly_amount_uses_double_straight_line_rate(): void
    {
        $this->assertEquals(400000.0, AssetDepreciation::monthly('declining_balance', 12000000, 0, 60, 0));
        $this->assertEquals(240000.0, AssetDepreciation::monthly('declining_balance', 12000000, 0, 60, 4800000, 0.4));
        $this->assertEquals(200000.0, AssetDepreciation::monthly('straight_line', 12000000, 0, 60, 0));
        $this->assertEquals(0.0, AssetDepreciation::monthly('straight_line', 12000000, 0, 60, 12000000));
        $this->assertEquals(1666.67, AssetDepreciation::monthly('declining_balance', 12000000, 0, 60, 11950000));
    }

    public function test_fiscal_depreciation_prorates_first_year_and_writes_off_by_final_year(): void
    {
        $group1 = ['life_years' => 4, 'straight_line_rate' => 25.0, 'declining_balance_rate' => 50.0];
        $this->assertEquals(2500000.0, AssetDepreciation::fiscalForYear(12000000, '2026-03-10', $group1, 'straight_line', 2026));
        $this->assertEquals(3000000.0, AssetDepreciation::fiscalForYear(12000000, '2026-03-10', $group1, 'straight_line', 2027));
        $this->assertEquals(0.0, AssetDepreciation::fiscalForYear(12000000, '2026-03-10', $group1, 'straight_line', 2025));
        $this->assertEquals(0.0, AssetDepreciation::fiscalForYear(12000000, '2026-03-10', $group1, 'straight_line', 2031));

        $total = 0.0;
        foreach (range(2026, 2030) as $year) {
            $total += AssetDepreciation::fiscalForYear(12000000, '2026-03-10', $group1, 'straight_line', $year);
        }
        $this->assertEquals(12000000.0, round($total, 2));

        $declining = 0.0;
        foreach (range(2026, 2030) as $year) {
            $declining += AssetDepreciation::fiscalForYear(12000000, '2026-03-10', $group1, 'declining_balance', $year);
        }
        $this->assertEquals(12000000.0, round($declining, 2));
        $this->assertEquals(6000000.0, AssetDepreciation::fiscalForYear(12000000, '2026-01-05', $group1, 'declining_balance', 2026));
    }

    public function test_asset_report_shows_book_value_fiscal_and_idle_assets(): void
    {
        $this->prepare();
        $base = ['category' => 'equipment', 'purchase_date' => now()->startOfYear()->toDateString(), 'purchase_cost' => 12000000, 'useful_life_months' => 48, 'salvage_value' => 0, 'funding' => 'none'];
        $this->post(route('assets.store'), ['name' => 'Komputer Kasir', 'fiscal_group' => 'group1'] + $base)->assertSessionHasNoErrors();
        $this->post(route('assets.store'), ['name' => 'Mesin Cadangan'] + $base)->assertSessionHasNoErrors();
        $idle = DB::table('business_assets')->where('name', 'Mesin Cadangan')->first();
        $this->patch(route('assets.status', $idle->id))->assertRedirect();

        $this->get(route('assets.report'))->assertOk()
            ->assertSee('Komputer Kasir')->assertSee('Rp 3.000.000')->assertSee('Mesin Cadangan')
            ->assertSee('Aset menganggur')->assertSee('belum punya kelompok fiskal');
    }

    private function createAssetWithEmployee(): array
    {
        $this->prepare();
        $employeeId = (string) \Illuminate\Support\Str::uuid();
        DB::table('employees')->insert(['id' => $employeeId, 'tenant_id' => DB::table('tenants')->value('id'), 'name' => 'Sari Karyawan', 'position' => 'Kasir', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->post(route('assets.store'), [
            'name' => 'Laptop Kantor', 'category' => 'equipment', 'purchase_date' => now()->subMonth()->toDateString(), 'purchase_cost' => 8000000,
            'useful_life_months' => 48, 'salvage_value' => 0, 'funding' => 'none', 'responsible_employee_id' => $employeeId,
        ])->assertSessionHasNoErrors();

        return [DB::table('business_assets')->first(), $employeeId];
    }

    public function test_asset_stores_and_shows_responsible_employee_and_rejects_unknown_one(): void
    {
        [$asset, $employeeId] = $this->createAssetWithEmployee();
        $this->assertSame($employeeId, $asset->responsible_employee_id);
        $this->get(route('assets.show', $asset->id))->assertOk()->assertSee('Sari Karyawan');
        $this->get(route('assets.report'))->assertOk()->assertSee('PJ Sari Karyawan');

        $this->post(route('assets.store'), [
            'name' => 'Printer', 'category' => 'equipment', 'purchase_date' => now()->toDateString(), 'purchase_cost' => 2000000,
            'useful_life_months' => 48, 'salvage_value' => 0, 'funding' => 'none', 'responsible_employee_id' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertSessionHasErrors('responsible_employee_id');
        $this->assertSame(1, DB::table('business_assets')->count());
    }

    public function test_asset_attachment_can_be_uploaded_viewed_and_deleted(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        [$asset] = $this->createAssetWithEmployee();

        $this->post(route('assets.attachments.store', $asset->id), ['kind' => 'photo', 'file' => \Illuminate\Http\UploadedFile::fake()->image('laptop.jpg', 200, 200)])->assertSessionHasNoErrors();
        $this->post(route('assets.attachments.store', $asset->id), ['kind' => 'receipt', 'file' => \Illuminate\Http\UploadedFile::fake()->create('nota.pdf', 100, 'application/pdf')])->assertSessionHasNoErrors();
        $this->assertSame(2, DB::table('asset_attachments')->count());

        $photo = DB::table('asset_attachments')->where('kind', 'photo')->first();
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($photo->path);
        $this->get(route('assets.show', $asset->id))->assertOk()->assertSee('nota.pdf');
        $this->get(route('assets.attachments.show', [$asset->id, $photo->id]))->assertOk();

        $this->delete(route('assets.attachments.destroy', [$asset->id, $photo->id]))->assertRedirect();
        \Illuminate\Support\Facades\Storage::disk('local')->assertMissing($photo->path);
        $this->assertSame(1, DB::table('asset_attachments')->count());
    }

    public function test_asset_attachment_rejects_pdf_as_photo_and_other_file_types(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        [$asset] = $this->createAssetWithEmployee();

        $this->post(route('assets.attachments.store', $asset->id), ['kind' => 'photo', 'file' => \Illuminate\Http\UploadedFile::fake()->create('foto.pdf', 100, 'application/pdf')])->assertSessionHasErrors('file');
        $this->post(route('assets.attachments.store', $asset->id), ['kind' => 'other', 'file' => \Illuminate\Http\UploadedFile::fake()->create('virus.exe', 10, 'application/octet-stream')])->assertSessionHasErrors('file');
        $this->assertSame(0, DB::table('asset_attachments')->count());
    }

    public function test_quick_mode_creates_asset_from_name_date_and_price_only(): void
    {
        $this->prepare();
        $this->post(route('assets.store'), ['quick' => 1, 'name' => 'Etalase Kaca', 'purchase_date' => now()->toDateString(), 'purchase_cost' => 2500000])->assertSessionHasNoErrors();

        $asset = DB::table('business_assets')->first();
        $this->assertSame('other', $asset->category);
        $this->assertSame(60, (int) $asset->useful_life_months);
        $this->assertNull($asset->acquisition_journal_entry_id);
        $this->assertSame(0, DB::table('journal_entries')->count());

        $this->post(route('assets.store'), ['quick' => 1, 'name' => 'Motor', 'category' => 'vehicle', 'purchase_date' => now()->toDateString(), 'purchase_cost' => 15000000])->assertSessionHasNoErrors();
        $this->assertSame(96, (int) DB::table('business_assets')->where('name', 'Motor')->value('useful_life_months'));

        $this->post(route('assets.store'), ['name' => 'Tanpa Quick', 'purchase_date' => now()->toDateString(), 'purchase_cost' => 1000])->assertSessionHasErrors(['category', 'useful_life_months', 'funding']);
    }

    public function test_simple_mode_hides_accounting_controls_and_accountant_mode_shows_them(): void
    {
        $this->prepare();
        $this->get(route('assets.index'))->assertOk()->assertDontSee('Posting penyusutan ke jurnal')->assertDontSee('Batas kapitalisasi');

        $this->post(route('assets.settings.save'), ['mode' => 'accountant'])->assertRedirect();
        $this->get(route('assets.index'))->assertOk()->assertSee('Posting penyusutan ke jurnal')->assertSee('Batas kapitalisasi');

        $this->post(route('assets.settings.save'), ['mode' => 'bebas'])->assertSessionHasErrors('mode');
    }

    public function test_asset_report_can_be_downloaded_as_csv(): void
    {
        $this->prepare();
        $this->post(route('assets.store'), ['quick' => 1, 'name' => 'Komputer Kasir', 'purchase_date' => now()->startOfYear()->toDateString(), 'purchase_cost' => 12000000])->assertSessionHasNoErrors();

        $response = $this->get(route('assets.report', ['format' => 'csv']));
        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $content = $response->streamedContent();
        $this->assertStringContainsString('kode,nama,kategori', $content);
        $this->assertStringContainsString('Komputer Kasir', $content);
    }
}
