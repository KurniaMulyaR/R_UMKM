@extends('layouts.app')
@section('title','Tulis di komunitas')
@section('crumb','Komunitas')
@section('content')
<div class="page-heading"><div><div class="eyebrow">KOMUNITAS</div><h1>Tulis baru</h1></div></div>
@include('community._nav')
<div class="card form-card"><form method="post" action="{{ route('community.store') }}" enctype="multipart/form-data">
@if($room)<input type="hidden" name="room_id" value="{{ $room->id }}"><p class="badge ok">Ruang privat: {{ $room->name }}</p>@endif@csrf
    <div class="form-grid">
        <label>Kategori<select name="category">@foreach($categories as $k => $l)<option value="{{ $k }}" @selected(old('category') === $k)>{{ $l }}</option>@endforeach</select></label>
        <label>Jenis<select name="kind">@foreach($kinds as $k => $l)<option value="{{ $k }}" @selected(old('kind') === $k)>{{ $l }}</option>@endforeach</select></label>
    </div>
    <label>Judul<input name="title" required minlength="8" maxlength="160" value="{{ old('title') }}"></label>
    <label>Isi<textarea name="body" rows="6" required minlength="10" maxlength="4000">{{ old('body') }}</textarea></label>
    <p class="optional">Jangan menulis nomor telepon, email, nomor identitas, data pelanggan, atau angka penjualan pribadi. Tulisan teks saja; belum ada unggah gambar.</p>
    <label>Tangkapan layar <span class="optional">opsional, maksimal 3 gambar jpg/png/webp</span><input type="file" name="images[]" accept="image/*" multiple></label>
    <label style="flex-direction:row;gap:8px;align-items:center"><input type="checkbox" name="redacted" value="1" @checked(old('redacted'))> Saya sudah menyamarkan data pelanggan, nomor telepon, dan angka penjualan pribadi di gambar.</label>
    @error('redacted')<div class="alert error">{{ $message }}</div>@enderror
    <label style="flex-direction:row;gap:8px;align-items:center"><input type="checkbox" name="adult" value="1" @checked(old('adult'))> Saya berusia dewasa dan menyetujui aturan komunitas: sopan, tanpa spam, tanpa data pribadi.</label>
    <div class="form-actions"><button class="btn btn-primary">Kirim</button></div>
</form></div>
@endsection
