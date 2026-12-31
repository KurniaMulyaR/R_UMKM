<!doctype html>
<html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Hak atas data pribadi - R Kasir</title><link rel="stylesheet" href="{{ asset('css/catalog.css') }}"></head>
<body><div class="wrap"><header class="hero"><h1>Hak atas data pribadi</h1><p>Ajukan akses, perbaikan, penghapusan data, penarikan persetujuan, atau keberatan.</p></header>
@if(session('success'))<div class="card">{{ session('success') }}</div>@endif
@if($errors->any())<div class="card">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ route('privacy.request.store') }}" class="card" style="display:grid;gap:10px">@csrf
<label>Nama<input name="requester_name" required maxlength="120" value="{{ old('requester_name') }}"></label>
<label>Email atau nomor WhatsApp untuk balasan<input name="requester_contact" required maxlength="160" value="{{ old('requester_contact') }}"></label>
<label>Nama toko terkait <small>(opsional)</small><input name="store_hint" maxlength="160" value="{{ old('store_hint') }}"></label>
<label>Jenis permintaan<select name="kind">@foreach($kinds as $k => $l)<option value="{{ $k }}" @selected(old('kind') === $k)>{{ $l }}</option>@endforeach</select></label>
<label>Rincian<textarea name="details" rows="5" required minlength="10" maxlength="2000">{{ old('details') }}</textarea></label>
<button class="btn">Kirim permintaan</button></form>
<div class="foot">Kami memverifikasi identitas Anda sebelum membuka atau menghapus data.</div></div></body></html>
