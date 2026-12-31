@extends('layouts.app')
@section('title','Ruang privat komunitas')
@section('crumb','Komunitas')
@section('content')
<div class="page-heading"><div><div class="eyebrow">KOMUNITAS</div><h1>Ruang privat</h1></div></div>
@include('community._nav')
@if($errors->any())<div class="alert error">{{ $errors->first() }}</div>@endif
@forelse($rooms as $r)
<div class="card" style="padding:14px;margin-bottom:10px"><b>{{ $r->name }}</b> <span class="badge">{{ $kinds[$r->kind] ?? $r->kind }}: {{ $r->label }}</span>
    @if($r->status === 'pending')<span class="badge">Menunggu persetujuan moderator</span>@else<a class="btn btn-secondary" href="{{ route('community.rooms.show', $r->id) }}">Buka</a>@endif
    <div>{{ $r->description }}</div></div>
@empty<p class="optional">Kamu belum ada di ruang privat.</p>@endforelse
<div class="card form-card"><h2>Gabung dengan kode undangan</h2><form method="post" action="{{ route('community.rooms.join') }}" style="display:flex;gap:8px">@csrf
    <input name="code" placeholder="Kode 10 karakter" maxlength="12" required><button class="btn btn-primary">Gabung</button></form></div>
<div class="card form-card"><h2>Minta ruang baru</h2><p class="optional">Untuk komunitas pengguna satu kota atau satu niche. Isi ruang hanya terlihat anggota, tetapi moderator R Tech bisa memeriksa bila ada laporan.</p>
<form method="post" action="{{ route('community.rooms.request') }}">@csrf
    <div class="form-grid"><label>Jenis<select name="kind">@foreach($kinds as $k => $l)<option value="{{ $k }}" @selected(old('kind') === $k)>{{ $l }}</option>@endforeach</select></label>
        <label>Kota atau niche<input name="label" value="{{ old('label') }}" required maxlength="80" placeholder="Bekasi / warung kelontong"></label>
        <label>Nama ruang<input name="name" value="{{ old('name') }}" required minlength="5" maxlength="80"></label></div>
    <label>Tujuan ruang<input name="description" value="{{ old('description') }}" required minlength="10" maxlength="300"></label>
    <label style="display:flex;gap:8px"><input type="checkbox" name="adult" value="1" @checked(old('adult'))> Saya dewasa dan setuju dengan aturan komunitas.</label>
    <div class="form-actions"><button class="btn btn-primary">Kirim permintaan</button></div></form></div>
@endsection
