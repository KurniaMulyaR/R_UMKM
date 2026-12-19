<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AttendancePhotoTest extends TestCase
{
    use RefreshDatabase;

    private string $employeeId;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function prepare(string $photoMode): void
    {
        Storage::fake('local');
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Foto', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('employees.store'), ['name' => 'Andi', 'position' => 'Kasir', 'base_salary' => 2300000])->assertSessionHasNoErrors();
        $this->employeeId = (string) DB::table('employees')->value('id');
        $this->post(route('attendance.employees.assign', $this->employeeId), ['pin' => '1234'])->assertSessionHasNoErrors();
        $this->post(route('attendance.settings.save'), ['photo_mode' => $photoMode])->assertSessionHasNoErrors();
        Carbon::setTestNow(Carbon::parse('2026-12-10 08:00', 'Asia/Jakarta'));
    }

    private function payload(array $extra = []): array
    {
        return ['employee_id' => $this->employeeId, 'pin' => '1234'] + $extra;
    }

    public function test_required_mode_rejects_clock_in_without_photo(): void
    {
        $this->prepare('required');

        $this->post(route('attendance.clock-in'), $this->payload())->assertSessionHasErrors('photo');
        $this->assertSame(0, DB::table('attendance_records')->count());
    }

    public function test_photo_is_stored_privately_and_shown_to_managers_only_through_the_route(): void
    {
        $this->prepare('required');

        $this->post(route('attendance.clock-in'), $this->payload(['photo' => UploadedFile::fake()->image('selfie.jpg', 200, 200)]))->assertSessionHasNoErrors();
        $record = DB::table('attendance_records')->first();
        $this->assertNotNull($record->in_photo_path);
        Storage::disk('local')->assertExists($record->in_photo_path);
        $this->assertStringStartsWith('attendance/', $record->in_photo_path);

        $this->get(route('attendance.photo', [$record->id, 'in']))->assertOk();
        $this->get(route('attendance.photo', [$record->id, 'out']))->assertNotFound();
        $this->get(route('attendance.index', ['date' => '2026-12-10']))->assertOk()->assertSee(route('attendance.photo', [$record->id, 'in']));
    }

    public function test_clock_out_photo_is_saved_and_non_images_are_refused(): void
    {
        $this->prepare('optional');
        $this->post(route('attendance.clock-in'), $this->payload())->assertSessionHasNoErrors();

        $this->post(route('attendance.clock-out'), $this->payload(['photo' => UploadedFile::fake()->create('virus.pdf', 10, 'application/pdf')]))->assertSessionHasErrors('photo');
        $this->post(route('attendance.clock-out'), $this->payload(['photo' => UploadedFile::fake()->image('pulang.png', 100, 100)]))->assertSessionHasNoErrors();

        $record = DB::table('attendance_records')->first();
        $this->assertNull($record->in_photo_path);
        $this->assertNotNull($record->out_photo_path);
    }

    public function test_photo_is_ignored_when_mode_is_off(): void
    {
        $this->prepare('off');

        $this->post(route('attendance.clock-in'), $this->payload(['photo' => UploadedFile::fake()->image('a.jpg')]))->assertSessionHasNoErrors();

        $this->assertNull(DB::table('attendance_records')->value('in_photo_path'));
    }
}
