@extends('layouts.app')
@section('title','Absen karyawan')
@section('crumb','Absensi')
@section('content')
<div class="page-heading"><div><div class="eyebrow">ABSENSI</div><h1>Absen karyawan</h1><p>Pilih nama, masukkan PIN, lalu absen masuk atau pulang. {{ $now->locale('id')->translatedFormat('l, d F Y') }}.</p></div></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<div class="card form-card">
<form method="post" id="clock-form" enctype="multipart/form-data" class="form-grid" style="grid-template-columns:2fr 1fr auto auto;align-items:end">@csrf
<label>Karyawan<select name="employee_id" required><option value="">Pilih karyawan</option>@foreach($employees as $employee)@php $rec = $records[$employee->id] ?? null; @endphp<option value="{{ $employee->id }}">{{ $employee->name }}@if($rec && $rec->clock_in_at) · masuk {{ \Illuminate\Support\Carbon::parse($rec->clock_in_at)->setTimezone($now->getTimezone())->format('H:i') }}@endif @if($rec && $rec->clock_out_at) · pulang {{ \Illuminate\Support\Carbon::parse($rec->clock_out_at)->setTimezone($now->getTimezone())->format('H:i') }}@endif</option>@endforeach</select></label>
<label>PIN<input type="password" name="pin" inputmode="numeric" maxlength="12" autocomplete="off" required></label>
<button class="btn btn-primary" formaction="{{ route('attendance.clock-in') }}">Absen masuk</button>
<button class="btn btn-secondary" formaction="{{ route('attendance.clock-out') }}">Absen pulang</button>
@if($photoMode !== 'off')<label style="grid-column:1/-1">Foto selfie @if($photoMode === 'required')<span class="optional">wajib</span>@else<span class="optional">opsional</span>@endif<input type="file" name="photo" accept="image/*" capture="user" @required($photoMode === 'required')></label>@endif
<input type="hidden" name="latitude" id="lat"><input type="hidden" name="longitude" id="lng">
</form><p class="muted">Lokasi perangkat disimpan bila diizinkan browser. PIN diatur pemilik atau manajer di Pengaturan absensi.</p></div>
<div class="card form-card" style="margin-top:12px"><h2>Ajukan cuti, izin, atau sakit</h2>
<form method="post" action="{{ route('attendance.leave') }}" class="form-grid" style="grid-template-columns:repeat(3,1fr)">@csrf
<label>Karyawan<select name="employee_id" required><option value="">Pilih</option>@foreach($employees as $employee)<option value="{{ $employee->id }}">{{ $employee->name }}</option>@endforeach</select></label>
<label>PIN<input type="password" name="pin" inputmode="numeric" maxlength="12" required></label>
<label>Jenis<select name="type">@foreach($leaveTypes as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
<label>Mulai<input type="date" name="start_date" required value="{{ $today }}"></label><label>Sampai<input type="date" name="end_date" required value="{{ $today }}"></label><label>Alasan<input name="reason" maxlength="255"></label>
<div class="form-actions"><button class="btn btn-secondary">Kirim pengajuan</button></div></form></div>
<div class="card form-card" style="margin-top:12px"><h2>Ajukan lembur</h2>
<form method="post" action="{{ route('attendance.overtime') }}" class="form-grid" style="grid-template-columns:repeat(3,1fr)">@csrf
<label>Karyawan<select name="employee_id" required><option value="">Pilih</option>@foreach($employees as $employee)<option value="{{ $employee->id }}">{{ $employee->name }}</option>@endforeach</select></label>
<label>PIN<input type="password" name="pin" inputmode="numeric" maxlength="12" required></label>
<label>Tanggal<input type="date" name="work_date" required value="{{ $today }}"></label><label>Jam lembur<input type="number" name="hours" min="0.25" max="16" step="0.25" required></label><label>Alasan<input name="reason" maxlength="255"></label>
<div class="form-actions"><button class="btn btn-secondary">Kirim pengajuan</button></div></form></div>
<div class="card form-card" style="margin-top:12px"><h2>Laporkan aset rusak</h2>
<form method="post" action="{{ route('attendance.damage') }}" enctype="multipart/form-data" class="form-grid" style="grid-template-columns:repeat(3,1fr)">@csrf
<label>Karyawan<select name="employee_id" required><option value="">Pilih</option>@foreach($employees as $employee)<option value="{{ $employee->id }}">{{ $employee->name }}</option>@endforeach</select></label>
<label>PIN<input type="password" name="pin" inputmode="numeric" maxlength="12" required></label>
<label>Aset<select name="business_asset_id" required><option value="">Pilih aset</option>@foreach($assets as $asset)<option value="{{ $asset->id }}">{{ $asset->code }} {{ $asset->name }}</option>@endforeach</select></label>
<label>Yang rusak<input name="description" minlength="5" maxlength="1000" required placeholder="mis. kompresor tidak dingin"></label>
<label>Foto <span class="optional">opsional</span><input type="file" name="photo" accept="image/*" capture="environment"></label>
<div class="form-actions"><button class="btn btn-secondary">Kirim laporan</button></div></form></div>
<script>if(navigator.geolocation){navigator.geolocation.getCurrentPosition(function(p){document.getElementById('lat').value=p.coords.latitude;document.getElementById('lng').value=p.coords.longitude;},function(){},{timeout:5000});}</script>
@endsection
