<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    private string $employeeId;

    private string $shiftId;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function prepare(string $now = '2026-12-10 09:00'): void
    {
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Toko Absensi', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        $this->post(route('employees.store'), ['name' => 'Andi', 'position' => 'Kasir', 'base_salary' => 2300000])->assertSessionHasNoErrors();
        $this->employeeId = (string) DB::table('employees')->value('id');
        $this->post(route('attendance.shifts.store'), ['name' => 'Pagi', 'start_time' => '08:00', 'end_time' => '17:00', 'late_tolerance_minutes' => 10, 'workdays' => [1, 2, 3, 4, 5]])->assertSessionHasNoErrors();
        $this->shiftId = (string) DB::table('attendance_shifts')->value('id');
        $this->post(route('attendance.employees.assign', $this->employeeId), ['attendance_shift_id' => $this->shiftId, 'pin' => '1234'])->assertSessionHasNoErrors();
        Carbon::setTestNow(Carbon::parse($now, 'Asia/Jakarta'));
    }

    private function clockIn(string $pin = '1234'): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('attendance.clock-in'), ['employee_id' => $this->employeeId, 'pin' => $pin]);
    }

    public function test_clock_in_requires_the_right_pin_and_counts_late_minutes_past_the_tolerance(): void
    {
        $this->prepare('2026-12-10 08:25');

        $this->clockIn('0000')->assertSessionHasErrors('pin');
        $this->assertSame(0, DB::table('attendance_records')->count());
        $this->clockIn()->assertSessionHasNoErrors();

        $record = DB::table('attendance_records')->first();
        $this->assertSame(25, (int) $record->late_minutes);
        $this->assertSame('self', $record->source);
        $this->clockIn()->assertSessionHasErrors('employee_id');
    }

    public function test_arriving_within_the_tolerance_is_not_late_and_clock_out_needs_a_clock_in(): void
    {
        $this->prepare('2026-12-10 08:05');
        $out = fn () => $this->post(route('attendance.clock-out'), ['employee_id' => $this->employeeId, 'pin' => '1234']);

        $out()->assertSessionHasErrors('employee_id');
        $this->clockIn()->assertSessionHasNoErrors();
        $this->assertSame(0, (int) DB::table('attendance_records')->value('late_minutes'));
        Carbon::setTestNow(Carbon::parse('2026-12-10 17:05', 'Asia/Jakarta'));
        $out()->assertSessionHasNoErrors();
        $this->assertNotNull(DB::table('attendance_records')->value('clock_out_at'));
        $out()->assertSessionHasErrors('employee_id');
    }

    public function test_employee_without_a_pin_cannot_clock_in(): void
    {
        $this->prepare();
        DB::table('employees')->update(['attendance_pin_hash' => null]);

        $this->clockIn()->assertSessionHasErrors('pin');
    }

    public function test_recap_counts_present_leave_and_absent_days_with_approved_requests_only(): void
    {
        $this->prepare();
        $this->post(route('attendance.manual'), ['employee_id' => $this->employeeId, 'work_date' => '2026-12-01', 'clock_in' => '08:30', 'clock_out' => '17:00'])->assertSessionHasNoErrors();
        $this->post(route('attendance.manual'), ['employee_id' => $this->employeeId, 'work_date' => '2026-12-02', 'clock_in' => '08:00'])->assertSessionHasNoErrors();
        $this->post(route('attendance.leave'), ['employee_id' => $this->employeeId, 'pin' => '1234', 'type' => 'sakit', 'start_date' => '2026-12-03', 'end_date' => '2026-12-04'])->assertSessionHasNoErrors();
        $this->post(route('attendance.leave'), ['employee_id' => $this->employeeId, 'pin' => '1234', 'type' => 'izin', 'start_date' => '2026-12-04', 'end_date' => '2026-12-04'])->assertSessionHasErrors('start_date');
        $leaveId = (string) DB::table('leave_requests')->value('id');

        $employees = DB::table('employees')->get();
        $before = \App\Support\AttendanceRecap::forMonth(DB::table('tenants')->first(), $employees, '2026-12', Carbon::now('Asia/Jakarta'))[$this->employeeId];
        $this->assertSame(0, $before['leave_days']);
        $this->assertSame(6, $before['absent_days']);

        $this->post(route('attendance.decide', ['leave', $leaveId]), ['decision' => 'approved'])->assertSessionHasNoErrors();
        $after = \App\Support\AttendanceRecap::forMonth(DB::table('tenants')->first(), $employees, '2026-12', Carbon::now('Asia/Jakarta'))[$this->employeeId];

        $this->assertSame(8, $after['workdays']);
        $this->assertSame(2, $after['present']);
        $this->assertSame(1, $after['late_days']);
        $this->assertSame(30, $after['late_minutes']);
        $this->assertSame(2, $after['leave_days']);
        $this->assertSame(4, $after['absent_days']);
        $this->assertSame(23, $after['month_workdays']);
        $this->post(route('attendance.decide', ['leave', $leaveId]), ['decision' => 'rejected'])->assertStatus(422);
    }

    public function test_payroll_is_filled_from_attendance_overtime_meals_and_deductions(): void
    {
        $this->prepare();
        $this->post(route('attendance.settings.save'), ['late_deduction_per_minute' => 1000, 'overtime_rate_per_hour' => 20000, 'meal_allowance_per_day' => 10000, 'deduct_absent' => 1])->assertSessionHasNoErrors();
        $this->post(route('attendance.manual'), ['employee_id' => $this->employeeId, 'work_date' => '2026-12-01', 'clock_in' => '08:30'])->assertSessionHasNoErrors();
        $this->post(route('attendance.manual'), ['employee_id' => $this->employeeId, 'work_date' => '2026-12-02', 'clock_in' => '08:00'])->assertSessionHasNoErrors();
        $this->post(route('attendance.overtime'), ['employee_id' => $this->employeeId, 'pin' => '1234', 'work_date' => '2026-12-02', 'hours' => 3])->assertSessionHasNoErrors();
        $this->post(route('attendance.overtime'), ['employee_id' => $this->employeeId, 'pin' => '1234', 'work_date' => '2026-12-03', 'hours' => 5])->assertSessionHasNoErrors();
        $approved = (string) DB::table('overtime_requests')->where('hours', 3)->value('id');
        $this->post(route('attendance.decide', ['overtime', $approved]), ['decision' => 'approved'])->assertSessionHasNoErrors();
        $this->post(route('payroll.store'), ['period' => '2026-12'])->assertSessionHasNoErrors();
        $runId = (string) DB::table('payroll_runs')->value('id');

        $this->post(route('attendance.payroll.fill', $runId))->assertSessionHasNoErrors();

        $item = DB::table('payroll_items')->first();
        $this->assertEquals(3 * 20000 + 2 * 10000, (float) $item->bonus);
        $this->assertEquals(30 * 1000 + 6 * 100000, (float) $item->deduction);
        $this->assertEquals(2300000 + 80000 - 630000, (float) $item->net_pay);
        $this->assertEquals((float) $item->net_pay, (float) DB::table('payroll_runs')->value('total_net'));
        $this->assertStringContainsString('hadir 2', (string) $item->notes);
    }

    public function test_pages_render_and_recap_exports_csv(): void
    {
        $this->prepare();
        $this->post(route('attendance.manual'), ['employee_id' => $this->employeeId, 'work_date' => '2026-12-10', 'clock_in' => '08:00'])->assertSessionHasNoErrors();

        foreach (['attendance.clock', 'attendance.index', 'attendance.requests', 'attendance.recap', 'attendance.settings'] as $name) {
            $this->get(route($name))->assertOk();
        }
        $csv = $this->get(route('attendance.recap', ['month' => '2026-12', 'export' => 'csv']));
        $csv->assertOk();
        $this->assertStringContainsString('Andi', $csv->getContent());
    }
}
