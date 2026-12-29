<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AssetImportTest extends TestCase
{
    use RefreshDatabase;

    private function prepare(): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Impor', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
    }

    private function upload(string $content): void
    {
        $this->post(route('data-transfer.upload', 'assets'), ['file' => UploadedFile::fake()->createWithContent('aset.csv', $content)])->assertSessionHasNoErrors();
    }

    private function batch(): object
    {
        return DB::table('import_batches')->orderByDesc('created_at')->first();
    }

    public function test_valid_rows_are_previewed_then_imported_as_assets_without_journal(): void
    {
        $this->prepare();
        DB::table('employees')->insert(['id' => (string) Str::uuid(), 'tenant_id' => DB::table('tenants')->value('id'), 'name' => 'Sari Karyawan', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->upload("nama;kategori;tanggal_beli;harga;umur_bulan;penanggung_jawab;kelompok_fiskal;metode\nFreezer;Peralatan;10/03/2025;\"Rp 6.000.000\";60;sari karyawan;group1;saldo menurun\nMotor Antar;kendaraan;2024-01-15;18000000;96;;;\n");

        $batch = $this->batch();
        $this->assertSame('assets', $batch->type);
        $this->assertSame(2, (int) $batch->valid_rows);
        $this->assertSame(0, DB::table('business_assets')->count());

        $this->post(route('data-transfer.approve', $batch->id))->assertRedirect();

        $this->assertSame(2, DB::table('business_assets')->count());
        $freezer = DB::table('business_assets')->where('name', 'Freezer')->first();
        $this->assertSame('2025-03-10', $freezer->purchase_date);
        $this->assertEquals(6000000.0, (float) $freezer->purchase_cost);
        $this->assertSame('declining_balance', $freezer->depreciation_method);
        $this->assertSame('group1', $freezer->fiscal_group);
        $this->assertNotNull($freezer->responsible_employee_id);
        $this->assertSame('vehicle', DB::table('business_assets')->where('name', 'Motor Antar')->value('category'));
        $this->assertSame(0, DB::table('journal_entries')->count());
    }

    public function test_invalid_rows_are_flagged_and_skipped_on_approval(): void
    {
        $this->prepare();
        $this->post(route('assets.settings.save'), ['capitalization_threshold' => 1000000])->assertRedirect();
        $this->upload("nama,kategori,tanggal_beli,harga,umur_bulan,kelompok_fiskal,metode\nOK,Peralatan,2025-01-01,5000000,60,,\n,Peralatan,2025-01-01,5000000,60,,\nKategori Aneh,Hewan,2025-01-01,5000000,60,,\nTanggal Rusak,Peralatan,31/02/2025,5000000,60,,\nMurah,Peralatan,2025-01-01,200000,60,,\nUmur Nol,Peralatan,2025-01-01,5000000,0,,\nRuko,Bangunan,2025-01-01,90000000,240,building,saldo menurun\nGrup Salah,Peralatan,2025-01-01,5000000,60,group9,\n");

        $batch = $this->batch();
        $this->assertSame(8, (int) $batch->total_rows);
        $this->assertSame(1, (int) $batch->valid_rows);
        $this->assertSame(7, (int) $batch->error_rows);

        $this->post(route('data-transfer.approve', $batch->id))->assertRedirect();
        $this->assertSame(1, DB::table('business_assets')->count());
        $this->assertSame('OK', DB::table('business_assets')->value('name'));
    }

    public function test_unknown_employee_is_left_empty_with_a_note_and_missing_columns_are_rejected(): void
    {
        $this->prepare();
        $this->upload("nama,tanggal_beli,harga,umur_bulan,penanggung_jawab\nMesin,2025-01-01,3000000,48,Orang Hilang\n");
        $row = json_decode($this->batch()->rows, true)[0];
        $this->assertSame([], $row['errors']);
        $this->assertNotEmpty($row['notes']);
        $this->assertNull($row['data']['responsible_employee_id']);

        $this->post(route('data-transfer.upload', 'assets'), ['file' => UploadedFile::fake()->createWithContent('x.csv', "nama,harga\nA,1000\n")])->assertSessionHasErrors('file');
    }

    public function test_template_download_lists_asset_columns(): void
    {
        $this->prepare();
        $this->get(route('data-transfer.template', 'assets'))->assertOk()->assertSee('tanggal_beli');
    }
}
