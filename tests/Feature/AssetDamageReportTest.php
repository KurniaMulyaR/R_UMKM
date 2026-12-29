<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AssetDamageReportTest extends TestCase
{
    use RefreshDatabase;

    private string $employeeId;

    private string $assetId;

    private function prepare(): void
    {
        Storage::fake('local');
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Uji', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->employeeId = (string) Str::uuid();
        DB::table('employees')->insert(['id' => $this->employeeId, 'tenant_id' => DB::table('tenants')->value('id'), 'name' => 'Sari Karyawan', 'status' => 'active', 'attendance_pin_hash' => Hash::make('1234'), 'created_at' => now(), 'updated_at' => now()]);
        $this->post(route('assets.store'), ['quick' => 1, 'name' => 'Freezer', 'purchase_date' => now()->subMonths(3)->toDateString(), 'purchase_cost' => 6000000])->assertSessionHasNoErrors();
        $this->assetId = (string) DB::table('business_assets')->value('id');
    }

    private function report(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('attendance.damage'), $overrides + ['employee_id' => $this->employeeId, 'pin' => '1234', 'business_asset_id' => $this->assetId, 'description' => 'Kompresor tidak dingin',
            'photo' => UploadedFile::fake()->image('rusak.jpg', 300, 300)]);
    }

    public function test_employee_with_pin_reports_damage_with_photo_and_wrong_pin_is_rejected(): void
    {
        $this->prepare();
        $this->report(['pin' => '9999']);
        $this->assertSame(0, DB::table('asset_damage_reports')->count());

        $this->report();
        $report = DB::table('asset_damage_reports')->first();
        $this->assertSame('open', $report->status);
        $this->assertSame($this->employeeId, $report->reported_by_employee_id);
        Storage::disk('local')->assertExists($report->photo_path);

        $this->get(route('assets.damage.index'))->assertOk()->assertSee('Kompresor tidak dingin')->assertSee('Sari Karyawan');
        $this->get(route('assets.show', $this->assetId))->assertOk()->assertSee('Dilaporkan rusak');
        $this->get(route('assets.damage.photo', $report->id))->assertOk();
    }

    public function test_report_requires_description_and_known_asset(): void
    {
        $this->prepare();
        $this->report(['description' => 'x'])->assertSessionHasErrors('description');
        $this->report(['business_asset_id' => (string) Str::uuid()])->assertSessionHasErrors('business_asset_id');
        $this->assertSame(0, DB::table('asset_damage_reports')->count());
    }

    public function test_taking_a_report_marks_service_due_today_and_resolving_closes_it(): void
    {
        $this->prepare();
        $this->report();
        $reportId = (string) DB::table('asset_damage_reports')->value('id');

        $this->post(route('assets.damage.take', $reportId))->assertRedirect();
        $this->assertSame('in_service', DB::table('asset_damage_reports')->value('status'));
        $this->assertSame(now()->toDateString(), DB::table('business_assets')->value('next_maintenance_due'));
        $this->post(route('assets.damage.take', $reportId))->assertNotFound();

        $this->post(route('assets.damage.resolve', $reportId), ['resolution_note' => 'Ganti kompresor'])->assertRedirect();
        $this->assertSame('resolved', DB::table('asset_damage_reports')->value('status'));
        $this->assertNotNull(DB::table('asset_damage_reports')->value('resolved_at'));
        $this->post(route('assets.damage.resolve', $reportId))->assertNotFound();
        $this->get(route('assets.damage.index', ['status' => 'closed']))->assertOk()->assertSee('Ganti kompresor');
    }
}
