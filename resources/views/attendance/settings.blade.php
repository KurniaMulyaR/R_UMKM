@extends('layouts.app')
@section('title','Pengaturan absensi')
@section('crumb','Absensi')
@section('content')
@php $rp = fn ($n) => (float) $n + 0; @endphp
<div class="page-heading"><div><div class="eyebrow">ABSENSI</div><h1>Pengaturan absensi</h1><p>Shift kerja, PIN karyawan, dan aturan yang dipakai saat mengisi payroll dari absensi.</p></div></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<div class="card form-card"><h2>Shift kerja</h2>
<div class="table-wrap"><table><thead><tr><th>NAMA</th><th>JAM</th><th>TOLERANSI</th><th>HARI KERJA</th></tr></thead><tbody>
@forelse($shifts as $shift)<tr><td>{{ $shift->name }}</td><td>{{ $shift->start_time }} - {{ $shift->end_time }}</td><td>{{ $shift->late_tolerance_minutes }} menit</td><td>{{ collect(explode(',', $shift->workdays))->map(fn ($day) => $weekdays[(int) $day])->implode(', ') }}</td></tr>
@empty<tr><td colspan="4" class="muted">Belum ada shift. Tanpa shift, hari kerja Senin-Sabtu dan tidak ada hitungan terlambat.</td></tr>@endforelse
</tbody></table></div>
<form method="post" action="{{ route('attendance.shifts.store') }}" class="form-grid" style="grid-template-columns:repeat(4,1fr);align-items:end;margin-top:12px">@csrf
<label>Nama shift<input name="name" required maxlength="80"></label><label>Jam masuk<input type="time" name="start_time" required value="08:00"></label><label>Jam pulang<input type="time" name="end_time" required value="17:00"></label><label>Toleransi terlambat (menit)<input type="number" name="late_tolerance_minutes" min="0" max="240" value="0"></label>
<div style="grid-column:1/-1">@foreach($weekdays as $number => $label)<label style="display:inline-block;margin-right:12px"><input type="checkbox" name="workdays[]" value="{{ $number }}" @checked($number <= 6)> {{ $label }}</label>@endforeach</div>
<div class="form-actions"><button class="btn btn-secondary">Tambah shift</button></div></form></div>
<div class="card section-card" style="margin-top:12px"><h2>Shift dan PIN karyawan</h2><div class="table-wrap"><table><thead><tr><th>KARYAWAN</th><th>SHIFT</th><th>PIN BARU</th><th></th></tr></thead><tbody>
@foreach($employees as $employee)<tr>
<td>{{ $employee->name }}<span class="td-sub">{{ $employee->attendance_pin_hash ? 'PIN sudah diatur' : 'Belum ada PIN' }}</span></td>
<td><select name="attendance_shift_id" form="emp-{{ $employee->id }}"><option value="">Tanpa shift</option>@foreach($shifts as $shift)<option value="{{ $shift->id }}" @selected($employee->attendance_shift_id === $shift->id)>{{ $shift->name }}</option>@endforeach</select></td>
<td><input name="pin" form="emp-{{ $employee->id }}" inputmode="numeric" maxlength="8" placeholder="4-8 angka" autocomplete="off"></td><td><button class="btn btn-secondary" form="emp-{{ $employee->id }}">Simpan</button></td></tr>@endforeach
</tbody></table></div>
@foreach($employees as $employee)<form id="emp-{{ $employee->id }}" method="post" action="{{ route('attendance.employees.assign', $employee->id) }}">@csrf</form>@endforeach</div>
<div class="card form-card" style="margin-top:12px"><h2>Aturan untuk payroll</h2>
<form method="post" action="{{ route('attendance.settings.save') }}">@csrf<div class="form-grid">
<label>Potongan terlambat per menit (Rp)<input type="number" name="late_deduction_per_minute" min="0" step="any" value="{{ $rp($settings['late_deduction_per_minute']) }}"></label>
<label>Tarif lembur per jam (Rp)<input type="number" name="overtime_rate_per_hour" min="0" step="any" value="{{ $rp($settings['overtime_rate_per_hour']) }}"></label>
<label>Uang makan per hari hadir (Rp)<input type="number" name="meal_allowance_per_day" min="0" step="any" value="{{ $rp($settings['meal_allowance_per_day']) }}"></label>
<label>Foto selfie saat absen<select name="photo_mode"><option value="off" @selected($settings['photo_mode'] === 'off')>Tidak dipakai</option><option value="optional" @selected($settings['photo_mode'] === 'optional')>Opsional</option><option value="required" @selected($settings['photo_mode'] === 'required')>Wajib</option></select></label>
<label><span><input type="checkbox" name="deduct_absent" value="1" @checked($settings['deduct_absent'])> Potong gaji untuk hari alpa (gaji pokok ÷ hari kerja sebulan)</span></label></div>
<p class="muted">Dipakai tombol "Isi dari absensi" di draft payroll. Cek aturan ketenagakerjaan atau konsultan HR sebelum memotong gaji.</p>
<div class="form-actions"><button class="btn btn-primary">Simpan aturan</button></div></form></div>
@endsection
