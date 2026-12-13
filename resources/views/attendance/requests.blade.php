@extends('layouts.app')
@section('title','Cuti & lembur')
@section('crumb','Absensi')
@section('content')
@php $labels = ['pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak']; $d = fn ($v) => \Illuminate\Support\Carbon::parse($v)->format('d/m/Y');
$decide = function ($kind, $row) { return $row->status === 'pending' ? '<form method="post" action="'.route('attendance.decide', [$kind, $row->id]).'" style="display:flex;gap:6px">'.csrf_field().'<input name="decision_note" placeholder="catatan" maxlength="255"><button class="btn btn-primary" name="decision" value="approved">Setujui</button><button class="btn btn-secondary" name="decision" value="rejected">Tolak</button></form>' : e($labels[$row->status]).($row->decision_note ? ' · '.e($row->decision_note) : ''); }; @endphp
<div class="page-heading"><div><div class="eyebrow">ABSENSI</div><h1>Cuti, izin, sakit & lembur</h1><p>Hanya pengajuan yang disetujui yang masuk rekap dan payroll.</p></div></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<h2>Cuti, izin, sakit</h2>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>KARYAWAN</th><th>JENIS</th><th>TANGGAL</th><th>ALASAN</th><th>KEPUTUSAN</th></tr></thead><tbody>
@forelse($leaves as $row)<tr><td>{{ $row->employee_name }}</td><td>{{ $leaveTypes[$row->type] }}</td><td>{{ $d($row->start_date) }} - {{ $d($row->end_date) }}</td><td>{{ $row->reason ?: '-' }}</td><td>{!! $decide('leave', $row) !!}</td></tr>
@empty<tr><td colspan="5" class="muted">Belum ada pengajuan.</td></tr>@endforelse
</tbody></table></div></div>
<h2 style="margin-top:20px">Lembur</h2>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>KARYAWAN</th><th>TANGGAL</th><th>JAM</th><th>ALASAN</th><th>KEPUTUSAN</th></tr></thead><tbody>
@forelse($overtimes as $row)<tr><td>{{ $row->employee_name }}</td><td>{{ $d($row->work_date) }}</td><td>{{ rtrim(rtrim(number_format((float) $row->hours, 2, ',', '.'), '0'), ',') }}</td><td>{{ $row->reason ?: '-' }}</td><td>{!! $decide('overtime', $row) !!}</td></tr>
@empty<tr><td colspan="5" class="muted">Belum ada pengajuan.</td></tr>@endforelse
</tbody></table></div></div>
@endsection
