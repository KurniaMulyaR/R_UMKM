@extends('layouts.app')
@section('title','Bagikan sumber daya')
@section('crumb','Komunitas')
@section('content')
<div class="page-heading"><div><div class="eyebrow">KOMUNITAS</div><h1>Bagikan panduan, video, atau templat</h1></div></div>
@include('community._nav')
<div class="card form-card"><form method="post" action="{{ route('community.library.store') }}">@csrf
    <div class="form-grid">
        <label>Jenis<select name="kind">@foreach($kinds as $k => $l)<option value="{{ $k }}" @selected(old('kind') === $k)>{{ $l }}</option>@endforeach</select></label>
        <label>Kategori<select name="category">@foreach($categories as $k => $l)<option value="{{ $k }}" @selected(old('category') === $k)>{{ $l }}</option>@endforeach</select></label>
        <label>Judul<input name="title" value="{{ old('title') }}" required minlength="8" maxlength="160"></label>
    </div>
    <label>Deskripsi singkat<input name="description" value="{{ old('description') }}" required minlength="10" maxlength="400"></label>
    <label>Isi panduan atau templat <span class="optional">teks biasa; untuk video kosongkan</span><textarea name="body" rows="8" maxlength="6000">{{ old('body') }}</textarea></label>
    <label>Tautan video <span class="optional">khusus video, https dari YouTube, Vimeo, TikTok, atau Instagram</span><input name="url" value="{{ old('url') }}" maxlength="300"></label>
    <p class="optional">Samarkan data pelanggan, nomor telepon, email, dan angka penjualan pribadi. Templat contoh harga memakai harga contoh, bukan harga rahasia usahamu.</p>
    <label style="display:flex;gap:8px"><input type="checkbox" name="permission" value="1" @checked(old('permission'))> Saya mengizinkan pengguna R Kasir lain memakai ulang sumber daya ini.</label>
    <label style="display:flex;gap:8px"><input type="checkbox" name="adult" value="1" @checked(old('adult'))> Saya dewasa dan setuju dengan aturan komunitas.</label>
    @if($errors->any())<div class="alert error">{{ $errors->first() }}</div>@endif
    <div class="form-actions"><button class="btn btn-primary">Kirim untuk diperiksa</button></div>
</form></div>
@endsection
