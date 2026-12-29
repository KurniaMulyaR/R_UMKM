<?php

namespace App\Http\Controllers;

use App\Support\AttendanceRecap;
use App\Support\PayrollCalculator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Absensi karyawan: masuk dan pulang dengan PIN (lokasi opsional), cuti/izin/sakit dan lembur dengan persetujuan,
 * rekap bulanan, dan pengisian potongan dan bonus payroll dari absensi.
 */
class AttendanceController extends Controller
{
    private const LEAVE_TYPES = ['cuti' => 'Cuti', 'izin' => 'Izin', 'sakit' => 'Sakit'];

    private const WEEKDAYS = [1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam', 5 => 'Jum', 6 => 'Sab', 7 => 'Min'];

    public function clock(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $today = now($tenant->timezone)->toDateString();
        $employees = $this->activeEmployees($tenant->id);
        $records = DB::table('attendance_records')->where('tenant_id', $tenant->id)->where('work_date', $today)->get()->keyBy('employee_id');

        return view('attendance.clock', ['employees' => $employees, 'records' => $records, 'leaveTypes' => self::LEAVE_TYPES, 'today' => $today, 'now' => now($tenant->timezone), 'photoMode' => AttendanceRecap::settings($tenant)['photo_mode'], 'assets' => DB::table('business_assets')->where('tenant_id', $tenant->id)->whereIn('status', ['active', 'inactive'])->orderBy('name')->get(['id', 'code', 'name'])]);
    }

    public function clockIn(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $this->validatedClock($request);
        $employee = $this->authenticateEmployee($tenant->id, $data['employee_id'], $data['pin']);
        $now = now($tenant->timezone);
        $date = $now->toDateString();
        $late = $this->lateMinutes($tenant, $employee, $now);
        $photo = $this->uploadedPhoto($request, $tenant);

        DB::transaction(function () use ($request, $tenant, $outlet, $employee, $now, $date, $late, $data, $photo) {
            $record = DB::table('attendance_records')->where('employee_id', $employee->id)->where('work_date', $date)->lockForUpdate()->first();
            if ($record && $record->clock_in_at) {
                throw ValidationException::withMessages(['employee_id' => $employee->name.' sudah absen masuk hari ini.']);
            }
            $recordId = $record->id ?? (string) Str::uuid();
            $values = ['clock_in_at' => $now, 'late_minutes' => $late, 'in_latitude' => $data['latitude'] ?? null, 'in_longitude' => $data['longitude'] ?? null, 'updated_at' => $now];
            if ($photo) {
                $values['in_photo_path'] = $this->storePhoto($photo, $tenant->id, $recordId, 'in');
            }
            if ($record) {
                DB::table('attendance_records')->where('id', $record->id)->update($values);
            } else {
                DB::table('attendance_records')->insert($values + ['id' => $recordId, 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'employee_id' => $employee->id, 'work_date' => $date, 'source' => 'self', 'created_at' => $now]);
            }
        });

        return back()->with('success', $employee->name.' absen masuk '.$now->format('H:i').($late > 0 ? ' (terlambat '.$late.' menit).' : '.'));
    }

    /** Karyawan melaporkan aset rusak dengan PIN; laporan masuk ke daftar tugas servis pemilik/manajer. */
    public function reportDamage(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate([
            'employee_id' => ['required', 'uuid'], 'pin' => ['required', 'string', 'max:12'],
            'business_asset_id' => ['required', \Illuminate\Validation\Rule::exists('business_assets', 'id')->where('tenant_id', $tenant->id)->whereIn('status', ['active', 'inactive'])],
            'description' => ['required', 'string', 'min:5', 'max:1000'], 'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);
        $employee = $this->authenticateEmployee($tenant->id, $data['employee_id'], $data['pin']);
        $now = now($tenant->timezone);
        $id = (string) Str::uuid();
        $path = $request->file('photo') ? $request->file('photo')->storeAs('assets/'.$tenant->id.'/'.$data['business_asset_id'], 'damage-'.$id.'.'.$request->file('photo')->extension(), 'local') : null;
        DB::table('asset_damage_reports')->insert(['id' => $id, 'tenant_id' => $tenant->id, 'business_asset_id' => $data['business_asset_id'], 'reported_by_employee_id' => $employee->id, 'description' => $data['description'], 'photo_path' => $path, 'status' => 'open', 'created_at' => $now, 'updated_at' => $now]);

        return back()->with('success', 'Laporan kerusakan terkirim. Pemilik atau manajer akan menindaklanjuti.');
    }

    public function clockOut(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $this->validatedClock($request);
        $employee = $this->authenticateEmployee($tenant->id, $data['employee_id'], $data['pin']);
        $now = now($tenant->timezone);
        $photo = $this->uploadedPhoto($request, $tenant);

        DB::transaction(function () use ($tenant, $employee, $now, $data, $photo) {
            $record = DB::table('attendance_records')->where('employee_id', $employee->id)->where('work_date', $now->toDateString())->lockForUpdate()->first();
            if (! $record || ! $record->clock_in_at) {
                throw ValidationException::withMessages(['employee_id' => $employee->name.' belum absen masuk hari ini.']);
            }
            if ($record->clock_out_at) {
                throw ValidationException::withMessages(['employee_id' => $employee->name.' sudah absen pulang hari ini.']);
            }
            $values = ['clock_out_at' => $now, 'out_latitude' => $data['latitude'] ?? null, 'out_longitude' => $data['longitude'] ?? null, 'updated_at' => $now];
            if ($photo) {
                $values['out_photo_path'] = $this->storePhoto($photo, $tenant->id, $record->id, 'out');
            }
            DB::table('attendance_records')->where('id', $record->id)->update($values);
        });

        return back()->with('success', $employee->name.' absen pulang '.$now->format('H:i').'.');
    }

    public function requestLeave(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate([
            'employee_id' => ['required', 'uuid'], 'pin' => ['required', 'string', 'max:12'], 'type' => ['required', 'in:'.implode(',', array_keys(self::LEAVE_TYPES))],
            'start_date' => ['required', 'date'], 'end_date' => ['required', 'date', 'after_or_equal:start_date'], 'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $employee = $this->authenticateEmployee($tenant->id, $data['employee_id'], $data['pin']);
        $overlap = DB::table('leave_requests')->where('employee_id', $employee->id)->whereIn('status', ['pending', 'approved'])->where('start_date', '<=', $data['end_date'])->where('end_date', '>=', $data['start_date'])->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['start_date' => 'Sudah ada pengajuan cuti atau izin pada tanggal tersebut.']);
        }
        $now = now($tenant->timezone);
        DB::table('leave_requests')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'type' => $data['type'], 'start_date' => $data['start_date'], 'end_date' => $data['end_date'],
            'reason' => $data['reason'] ?? null, 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now]);

        return back()->with('success', 'Pengajuan '.strtolower(self::LEAVE_TYPES[$data['type']]).' dikirim untuk disetujui.');
    }

    public function requestOvertime(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['employee_id' => ['required', 'uuid'], 'pin' => ['required', 'string', 'max:12'], 'work_date' => ['required', 'date'], 'hours' => ['required', 'numeric', 'gt:0', 'max:16'], 'reason' => ['nullable', 'string', 'max:255']]);
        $employee = $this->authenticateEmployee($tenant->id, $data['employee_id'], $data['pin']);
        $now = now($tenant->timezone);
        DB::table('overtime_requests')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'work_date' => $data['work_date'], 'hours' => round((float) $data['hours'], 2),
            'reason' => $data['reason'] ?? null, 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now]);

        return back()->with('success', 'Pengajuan lembur dikirim untuk disetujui.');
    }

    public function index(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('date')) ? (string) $request->query('date') : now($tenant->timezone)->toDateString();
        $employees = $this->activeEmployees($tenant->id);
        $records = DB::table('attendance_records')->where('tenant_id', $tenant->id)->where('work_date', $date)->get()->keyBy('employee_id');
        $onLeave = DB::table('leave_requests')->where('tenant_id', $tenant->id)->where('status', 'approved')->where('start_date', '<=', $date)->where('end_date', '>=', $date)->pluck('type', 'employee_id');

        return view('attendance.index', ['date' => $date, 'employees' => $employees, 'records' => $records, 'onLeave' => $onLeave, 'leaveTypes' => self::LEAVE_TYPES, 'tz' => $tenant->timezone,
            'pending' => DB::table('leave_requests')->where('tenant_id', $tenant->id)->where('status', 'pending')->count() + DB::table('overtime_requests')->where('tenant_id', $tenant->id)->where('status', 'pending')->count()]);
    }

    public function manual(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['employee_id' => ['required', 'uuid'], 'work_date' => ['required', 'date'], 'clock_in' => ['required', 'date_format:H:i'], 'clock_out' => ['nullable', 'date_format:H:i', 'after:clock_in'], 'note' => ['nullable', 'string', 'max:255']]);
        $employee = DB::table('employees')->where('tenant_id', $tenant->id)->where('id', $data['employee_id'])->first();
        abort_unless($employee !== null, 404);
        $in = Carbon::parse($data['work_date'].' '.$data['clock_in'], $tenant->timezone);
        $out = ! empty($data['clock_out']) ? Carbon::parse($data['work_date'].' '.$data['clock_out'], $tenant->timezone) : null;
        $now = now($tenant->timezone);
        $values = ['clock_in_at' => $in, 'clock_out_at' => $out, 'late_minutes' => $this->lateMinutes($tenant, $employee, $in), 'source' => 'manual', 'note' => $data['note'] ?? null, 'updated_at' => $now];
        $existing = DB::table('attendance_records')->where('employee_id', $employee->id)->where('work_date', $data['work_date'])->first();
        if ($existing) {
            DB::table('attendance_records')->where('id', $existing->id)->update($values);
        } else {
            DB::table('attendance_records')->insert($values + ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'outlet_id' => $outlet->id, 'employee_id' => $employee->id, 'work_date' => $data['work_date'], 'created_at' => $now]);
        }
        $this->audit($tenant->id, $outlet->id, 'attendance.manual', $employee->id, ['date' => $data['work_date'], 'in' => $data['clock_in'], 'out' => $data['clock_out'] ?? null]);

        return back()->with('success', 'Absensi '.$employee->name.' dicatat manual.');
    }

    public function requests(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');
        $leaves = DB::table('leave_requests')->join('employees', 'employees.id', '=', 'leave_requests.employee_id')->where('leave_requests.tenant_id', $tenant->id)->orderByRaw("case when leave_requests.status = 'pending' then 0 else 1 end")->orderByDesc('leave_requests.created_at')->limit(100)->get(['leave_requests.*', 'employees.name as employee_name']);
        $overtimes = DB::table('overtime_requests')->join('employees', 'employees.id', '=', 'overtime_requests.employee_id')->where('overtime_requests.tenant_id', $tenant->id)->orderByRaw("case when overtime_requests.status = 'pending' then 0 else 1 end")->orderByDesc('overtime_requests.created_at')->limit(100)->get(['overtime_requests.*', 'employees.name as employee_name']);

        return view('attendance.requests', ['leaves' => $leaves, 'overtimes' => $overtimes, 'leaveTypes' => self::LEAVE_TYPES]);
    }

    public function decide(Request $request, string $kind, string $id): RedirectResponse
    {
        abort_unless(in_array($kind, ['leave', 'overtime'], true), 404);
        $tenant = $request->attributes->get('tenant');
        $outlet = $request->attributes->get('outlet');
        $data = $request->validate(['decision' => ['required', 'in:approved,rejected'], 'decision_note' => ['nullable', 'string', 'max:255']]);
        $table = $kind === 'leave' ? 'leave_requests' : 'overtime_requests';
        $now = now($tenant->timezone);
        $updated = DB::table($table)->where('tenant_id', $tenant->id)->where('id', $id)->where('status', 'pending')->update(['status' => $data['decision'], 'decided_by_user_id' => auth()->id(), 'decided_at' => $now, 'decision_note' => $data['decision_note'] ?? null, 'updated_at' => $now]);
        abort_unless($updated === 1, 422, 'Pengajuan sudah diputuskan atau tidak ditemukan.');
        $this->audit($tenant->id, $outlet->id, 'attendance.'.$kind.'_'.$data['decision'], $id, []);

        return back()->with('success', $data['decision'] === 'approved' ? 'Pengajuan disetujui.' : 'Pengajuan ditolak.');
    }

    public function recap(Request $request): View|Response
    {
        $tenant = $request->attributes->get('tenant');
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')) ? (string) $request->query('month') : now($tenant->timezone)->format('Y-m');
        $employees = DB::table('employees')->where('tenant_id', $tenant->id)->where('status', 'active')->orderBy('name')->get();
        $rows = AttendanceRecap::forMonth($tenant, $employees, $month, now($tenant->timezone));

        if ($request->query('export') === 'csv') {
            $lines = [['Karyawan', 'Hari kerja', 'Hadir', 'Hari terlambat', 'Menit terlambat', 'Cuti/izin/sakit (disetujui)', 'Alpa', 'Lembur disetujui (jam)']];
            foreach ($employees as $employee) {
                $r = $rows[$employee->id];
                $lines[] = [$employee->name, $r['workdays'], $r['present'], $r['late_days'], $r['late_minutes'], $r['leave_days'], $r['absent_days'], $r['overtime_hours']];
            }
            $handle = fopen('php://temp', 'r+');
            foreach ($lines as $line) {
                fputcsv($handle, $line, ',', '"', '');
            }
            rewind($handle);
            $csv = stream_get_contents($handle);
            fclose($handle);

            return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="rekap-absensi-'.$month.'.csv"']);
        }

        return view('attendance.recap', ['month' => $month, 'employees' => $employees, 'rows' => $rows]);
    }

    public function settings(Request $request): View
    {
        $tenant = $request->attributes->get('tenant');

        return view('attendance.settings', [
            'shifts' => DB::table('attendance_shifts')->where('tenant_id', $tenant->id)->orderBy('name')->get(), 'employees' => DB::table('employees')->where('tenant_id', $tenant->id)->where('status', 'active')->orderBy('name')->get(),
            'settings' => AttendanceRecap::settings($tenant), 'weekdays' => self::WEEKDAYS,
        ]);
    }

    public function storeShift(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'start_time' => ['required', 'date_format:H:i'], 'end_time' => ['required', 'date_format:H:i'], 'late_tolerance_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'workdays' => ['required', 'array', 'min:1'], 'workdays.*' => ['integer', 'between:1,7']]);
        $now = now($tenant->timezone);
        DB::table('attendance_shifts')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => $data['name'], 'start_time' => $data['start_time'], 'end_time' => $data['end_time'],
            'late_tolerance_minutes' => (int) ($data['late_tolerance_minutes'] ?? 0), 'workdays' => collect($data['workdays'])->map(fn ($day) => (int) $day)->unique()->sort()->implode(','), 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);

        return back()->with('success', 'Shift kerja disimpan.');
    }

    public function assignEmployee(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['attendance_shift_id' => ['nullable', 'uuid'], 'pin' => ['nullable', 'digits_between:4,8']]);
        abort_unless(DB::table('employees')->where('tenant_id', $tenant->id)->where('id', $id)->exists(), 404);
        if (! empty($data['attendance_shift_id'])) {
            abort_unless(DB::table('attendance_shifts')->where('tenant_id', $tenant->id)->where('id', $data['attendance_shift_id'])->exists(), 404);
        }
        $values = ['attendance_shift_id' => ($data['attendance_shift_id'] ?? null) ?: null, 'updated_at' => now()];
        if (! empty($data['pin'])) {
            $values['attendance_pin_hash'] = Hash::make($data['pin']);
        }
        DB::table('employees')->where('id', $id)->update($values);
        $this->audit($tenant->id, $request->attributes->get('outlet')->id, 'attendance.employee_assigned', $id, ['pin_changed' => ! empty($data['pin'])]);

        return back()->with('success', 'Pengaturan absensi karyawan disimpan.');
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate(['late_deduction_per_minute' => ['nullable', 'numeric', 'min:0', 'max:10000000'], 'overtime_rate_per_hour' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'meal_allowance_per_day' => ['nullable', 'numeric', 'min:0', 'max:100000000'], 'deduct_absent' => ['nullable', 'boolean'], 'photo_mode' => ['nullable', 'in:off,optional,required']]);
        $settings = json_decode((string) $tenant->settings, true) ?: [];
        $settings['attendance'] = ['late_deduction_per_minute' => (float) ($data['late_deduction_per_minute'] ?? 0), 'overtime_rate_per_hour' => (float) ($data['overtime_rate_per_hour'] ?? 0),
            'meal_allowance_per_day' => (float) ($data['meal_allowance_per_day'] ?? 0), 'deduct_absent' => $request->boolean('deduct_absent'), 'photo_mode' => $data['photo_mode'] ?? 'off'];
        DB::table('tenants')->where('id', $tenant->id)->update(['settings' => json_encode($settings), 'updated_at' => now()]);

        return back()->with('success', 'Aturan absensi untuk payroll disimpan.');
    }

    /**
     * Isi bonus dan potongan draft payroll dari rekap absensi periode itu. Menimpa isian bonus dan potongan yang ada.
     */
    public function fillPayroll(Request $request, string $id): RedirectResponse
    {
        $tenant = $request->attributes->get('tenant');
        $run = DB::table('payroll_runs')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        abort_unless($run !== null, 404);
        abort_unless($run->status === 'draft', 422, 'Payroll yang sudah diposting tidak bisa diubah.');
        $settings = AttendanceRecap::settings($tenant);
        $items = DB::table('payroll_items')->where('payroll_run_id', $id)->get();
        $employees = DB::table('employees')->where('tenant_id', $tenant->id)->whereIn('id', $items->pluck('employee_id'))->get();
        $recap = AttendanceRecap::forMonth($tenant, $employees, $run->period_key, now($tenant->timezone));

        DB::transaction(function () use ($items, $recap, $settings, $tenant, $id) {
            foreach ($items as $item) {
                $r = $recap[$item->employee_id];
                $bonus = round($r['overtime_hours'] * $settings['overtime_rate_per_hour'] + $r['present'] * $settings['meal_allowance_per_day'], 2);
                $dailyRate = $r['month_workdays'] > 0 ? (float) $item->base_salary / $r['month_workdays'] : 0.0;
                $deduction = round($r['late_minutes'] * $settings['late_deduction_per_minute'] + ($settings['deduct_absent'] ? $r['absent_days'] * $dailyRate : 0), 2);
                $gross = (float) $item->base_salary + (float) $item->allowance + $bonus;
                $advance = min((float) $item->advance_deduction, $gross);
                $deduction = min($deduction, $gross - $advance);
                $note = 'Absensi: hadir '.$r['present'].', telat '.$r['late_minutes'].' mnt, alpa '.$r['absent_days'].' hari, lembur '.rtrim(rtrim(number_format($r['overtime_hours'], 2, '.', ''), '0'), '.').' jam';
                DB::table('payroll_items')->where('id', $item->id)->update(['bonus' => $bonus, 'deduction' => $deduction, 'notes' => $note, 'updated_at' => now()]);
            }
            PayrollCalculator::recalculate($tenant, $id);
        });

        return redirect()->route('payroll.show', $id)->with('success', 'Bonus dan potongan diisi dari absensi. Periksa lalu simpan atau ubah seperlunya.');
    }

    public function photo(Request $request, string $id, string $kind): StreamedResponse
    {
        $tenant = $request->attributes->get('tenant');
        abort_unless(in_array($kind, ['in', 'out'], true), 404);
        $record = DB::table('attendance_records')->where('tenant_id', $tenant->id)->where('id', $id)->first();
        $path = $record ? $record->{$kind.'_photo_path'} : null;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function uploadedPhoto(Request $request, object $tenant): ?\Illuminate\Http\UploadedFile
    {
        $mode = AttendanceRecap::settings($tenant)['photo_mode'];
        if ($mode === 'off') {
            return null;
        }
        $request->validate(['photo' => [$mode === 'required' ? 'required' : 'nullable', 'image', 'mimes:jpeg,png,webp', 'max:6144']], ['photo.required' => 'Foto selfie wajib diambil untuk absen.', 'photo.image' => 'Berkas harus berupa foto.', 'photo.max' => 'Foto terlalu besar (maksimal 6 MB).']);

        return $request->file('photo');
    }

    /**
     * Foto disimpan privat (tidak bisa diakses lewat URL publik) dan hanya dibuka lewat route berotorisasi.
     */
    private function storePhoto(\Illuminate\Http\UploadedFile $file, string $tenantId, string $recordId, string $kind): string
    {
        $extension = strtolower($file->guessExtension() ?: 'jpg');

        return $file->storeAs('attendance/'.$tenantId, $recordId.'-'.$kind.'.'.$extension, 'local');
    }

    /**
     * @return array{employee_id: string, pin: string, latitude?: float|null, longitude?: float|null}
     */
    private function validatedClock(Request $request): array
    {
        return $request->validate(['employee_id' => ['required', 'uuid'], 'pin' => ['required', 'string', 'max:12'], 'latitude' => ['nullable', 'numeric', 'between:-90,90'], 'longitude' => ['nullable', 'numeric', 'between:-180,180']]);
    }

    private function authenticateEmployee(string $tenantId, string $employeeId, string $pin): object
    {
        $employee = DB::table('employees')->where('tenant_id', $tenantId)->where('id', $employeeId)->where('status', 'active')->first();
        abort_unless($employee !== null, 404);
        if (! $employee->attendance_pin_hash) {
            throw ValidationException::withMessages(['pin' => $employee->name.' belum punya PIN absensi. Minta pemilik atau manajer mengaturnya.']);
        }
        if (! Hash::check($pin, $employee->attendance_pin_hash)) {
            throw ValidationException::withMessages(['pin' => 'PIN salah.']);
        }

        return $employee;
    }

    private function lateMinutes(object $tenant, object $employee, Carbon $at): int
    {
        if (! $employee->attendance_shift_id) {
            return 0;
        }
        $shift = DB::table('attendance_shifts')->where('tenant_id', $tenant->id)->where('id', $employee->attendance_shift_id)->first();
        if (! $shift) {
            return 0;
        }
        $start = Carbon::parse($at->toDateString().' '.$shift->start_time, $tenant->timezone);
        $after = $at->gt($start) ? (int) $start->diffInMinutes($at) : 0;

        return $after > (int) $shift->late_tolerance_minutes ? $after : 0;
    }

    /**
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function activeEmployees(string $tenantId)
    {
        return DB::table('employees')->where('tenant_id', $tenantId)->where('status', 'active')->orderBy('name')->get(['id', 'name', 'position', 'attendance_shift_id', 'attendance_pin_hash']);
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function audit(string $tenantId, string $outletId, string $action, string $subjectId, array $after): void
    {
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'actor_user_id' => auth()->id(), 'action' => $action, 'subject_type' => 'attendance',
            'subject_id' => $subjectId, 'after' => json_encode($after), 'occurred_at' => now()]);
    }
}
