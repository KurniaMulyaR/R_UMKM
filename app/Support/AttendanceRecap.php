<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rekap absensi bulanan per karyawan. Hari kerja mengikuti shift karyawan (default Senin sampai Sabtu).
 */
class AttendanceRecap
{
    public const DEFAULT_WORKDAYS = [1, 2, 3, 4, 5, 6];

    /**
     * @return array{late_deduction_per_minute: float, overtime_rate_per_hour: float, meal_allowance_per_day: float, deduct_absent: bool, photo_mode: string}
     */
    public static function settings(object $tenant): array
    {
        $stored = (json_decode((string) $tenant->settings, true) ?: [])['attendance'] ?? [];

        return ['late_deduction_per_minute' => (float) ($stored['late_deduction_per_minute'] ?? 0), 'overtime_rate_per_hour' => (float) ($stored['overtime_rate_per_hour'] ?? 0),
            'meal_allowance_per_day' => (float) ($stored['meal_allowance_per_day'] ?? 0), 'deduct_absent' => (bool) ($stored['deduct_absent'] ?? false),
            'photo_mode' => in_array($stored['photo_mode'] ?? 'off', ['off', 'optional', 'required'], true) ? ($stored['photo_mode'] ?? 'off') : 'off'];
    }

    /**
     * @param  Collection<int, object>  $employees
     * @return array<string, array{present: int, late_days: int, late_minutes: int, leave_days: int, absent_days: int, overtime_hours: float, workdays: int, month_workdays: int}>
     */
    public static function forMonth(object $tenant, Collection $employees, string $month, ?Carbon $today = null): array
    {
        $tz = $tenant->timezone;
        $start = Carbon::parse($month.'-01', $tz)->startOfDay();
        $end = (clone $start)->endOfMonth()->startOfDay();
        $cut = $today ? $today->copy()->startOfDay() : $end;
        if ($cut->gt($end)) {
            $cut = $end;
        }
        $ids = $employees->pluck('id')->all();
        $records = DB::table('attendance_records')->where('tenant_id', $tenant->id)->whereIn('employee_id', $ids)->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])->whereNotNull('clock_in_at')->get()->groupBy('employee_id');
        $leaves = DB::table('leave_requests')->where('tenant_id', $tenant->id)->whereIn('employee_id', $ids)->where('status', 'approved')->where('start_date', '<=', $end->toDateString())->where('end_date', '>=', $start->toDateString())->get()->groupBy('employee_id');
        $overtime = DB::table('overtime_requests')->where('tenant_id', $tenant->id)->whereIn('employee_id', $ids)->where('status', 'approved')->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])->get()->groupBy('employee_id');
        $shifts = DB::table('attendance_shifts')->where('tenant_id', $tenant->id)->get()->keyBy('id');

        $result = [];
        foreach ($employees as $employee) {
            $shift = $employee->attendance_shift_id ? ($shifts[$employee->attendance_shift_id] ?? null) : null;
            $workdays = $shift ? array_map('intval', explode(',', $shift->workdays)) : self::DEFAULT_WORKDAYS;
            $recordDates = ($records[$employee->id] ?? collect())->pluck('work_date')->map(fn ($date) => substr((string) $date, 0, 10))->flip();
            $leaveDates = [];
            foreach ($leaves[$employee->id] ?? [] as $leave) {
                for ($d = Carbon::parse($leave->start_date, $tz); $d->lte(Carbon::parse($leave->end_date, $tz)); $d->addDay()) {
                    $leaveDates[$d->toDateString()] = true;
                }
            }
            $row = ['present' => ($records[$employee->id] ?? collect())->filter(fn ($record) => substr((string) $record->work_date, 0, 10) <= $cut->toDateString())->count(), 'late_days' => 0, 'late_minutes' => 0,
                'leave_days' => 0, 'absent_days' => 0, 'overtime_hours' => round((float) ($overtime[$employee->id] ?? collect())->sum('hours'), 2), 'workdays' => 0, 'month_workdays' => 0];
            foreach ($records[$employee->id] ?? [] as $record) {
                if ((int) $record->late_minutes > 0) {
                    $row['late_days']++;
                    $row['late_minutes'] += (int) $record->late_minutes;
                }
            }
            for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
                if (! in_array($day->isoWeekday(), $workdays, true) || ($employee->joined_on && $day->toDateString() < $employee->joined_on)) {
                    continue;
                }
                $row['month_workdays']++;
                if ($day->gt($cut)) {
                    continue;
                }
                $row['workdays']++;
                $date = $day->toDateString();
                if (isset($recordDates[$date])) {
                    continue;
                }
                isset($leaveDates[$date]) ? $row['leave_days']++ : $row['absent_days']++;
            }
            $result[$employee->id] = $row;
        }

        return $result;
    }
}
