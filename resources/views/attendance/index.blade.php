@extends('layouts.app')
@section('title','Absensi harian')
@section('crumb','Absensi')
@section('content')
@php $tzTime = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->setTimezone($tz)->format('H:i') : '-'; @endphp
<div class="page-heading"><div><div class="eyebrow">ABSENSI</div><h1>Absensi harian</h1><p>@if($pending > 0)<b>{{ $pending }} pengajuan cuti atau lembur</b> menunggu keputusan. <a href="{{ route('attendance.requests') }}">Lihat</a>@else Tidak ada pengajuan yang menunggu.@endif</p></div></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<form method="get" class="card form-card" style="margin-bottom:12px"><label>Tanggal<input type="date" name="date" value="{{ $date }}" onchange="this.form.submit()"></label></form>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>KARYAWAN</th><th>MASUK</th><th>PULANG</th><th>TERLAMBAT</th><th>FOTO</th><th>KETERANGAN</th></tr></thead><tbody>
@foreach($employees as $employee)@php $rec = $records[$employee->id] ?? null; @endphp
<tr><td>{{ $employee->name }}<span class="td-sub">{{ $employee->position }}</span></td><td>{{ $rec ? $tzTime($rec->clock_in_at) : '-' }}</td><td>{{ $rec ? $tzTime($rec->clock_out_at) : '-' }}</td>
<td>{{ $rec && $rec->late_minutes > 0 ? $rec->late_minutes.' menit' : '-' }}</td>
<td>@if($rec && $rec->in_photo_path)<a href="{{ route('attendance.photo', [$rec->id, 'in']) }}" target="_blank" rel="noopener"><img src="{{ route('attendance.photo', [$rec->id, 'in']) }}" alt="Foto masuk" loading="lazy" style="width:36px;height:36px;object-fit:cover;border-radius:6px"></a>@endif @if($rec && $rec->out_photo_path)<a href="{{ route('attendance.photo', [$rec->id, 'out']) }}" target="_blank" rel="noopener"><img src="{{ route('attendance.photo', [$rec->id, 'out']) }}" alt="Foto pulang" loading="lazy" style="width:36px;height:36px;object-fit:cover;border-radius:6px"></a>@endif @if(! $rec || (! $rec->in_photo_path && ! $rec->out_photo_path))-@endif</td>
<td>@if($rec){{ $rec->source === 'manual' ? 'Dicatat manual' : 'Absen sendiri' }}{{ $rec->note ? ' · '.$rec->note : '' }}@elseif(isset($onLeave[$employee->id])){{ $leaveTypes[$onLeave[$employee->id]] }} (disetujui)@else Belum absen @endif</td></tr>
@endforeach
</tbody></table></div></div>
<div class="card form-card" style="margin-top:12px"><h2>Catat manual</h2><p class="muted">Untuk karyawan yang lupa absen atau tanpa PIN.</p>
<form method="post" action="{{ route('attendance.manual') }}" class="form-grid" style="grid-template-columns:repeat(5,1fr);align-items:end">@csrf
<label>Karyawan<select name="employee_id" required>@foreach($employees as $employee)<option value="{{ $employee->id }}">{{ $employee->name }}</option>@endforeach</select></label>
<label>Tanggal<input type="date" name="work_date" required value="{{ $date }}"></label><label>Masuk<input type="time" name="clock_in" required></label><label>Pulang<input type="time" name="clock_out"></label><label>Catatan<input name="note" maxlength="255"></label>
<div class="form-actions"><button class="btn btn-secondary">Simpan</button></div></form></div>
@endsection
