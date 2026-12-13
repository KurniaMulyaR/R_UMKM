@extends('layouts.app')
@section('title','Rekap absensi')
@section('crumb','Absensi')
@section('content')
<div class="page-heading"><div><div class="eyebrow">ABSENSI</div><h1>Rekap absensi</h1><p>Hari kerja mengikuti shift karyawan (tanpa shift: Senin sampai Sabtu). Alpa = hari kerja tanpa absen dan tanpa cuti, izin, atau sakit yang disetujui.</p></div>
<a class="btn btn-secondary" href="{{ route('attendance.recap', ['month' => $month, 'export' => 'csv']) }}">Ekspor CSV</a></div>
<form method="get" class="card form-card" style="margin-bottom:12px"><label>Bulan<input type="month" name="month" value="{{ $month }}" onchange="this.form.submit()"></label></form>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>KARYAWAN</th><th>HARI KERJA</th><th>HADIR</th><th>TERLAMBAT</th><th>CUTI/IZIN/SAKIT</th><th>ALPA</th><th>LEMBUR (JAM)</th></tr></thead><tbody>
@forelse($employees as $employee)@php $r = $rows[$employee->id]; @endphp
<tr><td>{{ $employee->name }}</td><td>{{ $r['workdays'] }}</td><td>{{ $r['present'] }}</td><td>{{ $r['late_days'] }} hari ({{ $r['late_minutes'] }} mnt)</td><td>{{ $r['leave_days'] }}</td><td>{{ $r['absent_days'] }}</td><td>{{ rtrim(rtrim(number_format($r['overtime_hours'], 2, ',', '.'), '0'), ',') ?: '0' }}</td></tr>
@empty<tr><td colspan="7" class="muted">Belum ada karyawan aktif.</td></tr>@endforelse
</tbody></table></div></div>
@endsection
