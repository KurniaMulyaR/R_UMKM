@extends('layouts.app')
@section('title','PIN diskon')
@section('crumb','PIN diskon')
@section('content')
<div class="page-heading"><div><div class="eyebrow">KEAMANAN KASIR</div><h1>PIN persetujuan diskon</h1><p>Kasir yang memberi potongan manual di atas batas perlu PIN dari owner atau manager. Setiap persetujuan tercatat di audit log.</p></div></div>
@if(($currentRole->key ?? '') === 'owner')
<div class="card form-card" style="margin-bottom:20px"><h2>Aturan persetujuan</h2>
<form method="post" action="{{ route('approval-pin.settings') }}">@csrf @method('PUT')
<div class="form-grid">
<label>Persetujuan PIN<select name="enabled"><option value="1" @selected($settings['enabled'])>Aktif</option><option value="0" @selected(! $settings['enabled'])>Nonaktif</option></select></label>
<label>Batas tanpa PIN (% dari belanja)<input name="limit_percent" type="number" min="0" max="100" step="0.01" value="{{ rtrim(rtrim(number_format($settings['limit_percent'], 2, '.', ''), '0'), '.') ?: 0 }}" required></label>
</div>
<p class="muted">Isi 0 agar semua potongan manual dari kasir perlu PIN. Owner dan manager tidak perlu PIN.</p>
<div class="form-actions"><button class="btn btn-primary">Simpan aturan</button></div></form></div>
@endif
<div class="card form-card"><h2>{{ $hasPin ? 'Ganti PIN saya' : 'Buat PIN saya' }}</h2>
<form method="post" action="{{ route('approval-pin.update') }}">@csrf @method('PUT')
<div class="form-grid">
<label>PIN baru (4–8 angka)<input name="pin" type="password" inputmode="numeric" pattern="[0-9]{4,8}" maxlength="8" required autocomplete="new-password"></label>
<label>Ulangi PIN<input name="pin_confirmation" type="password" inputmode="numeric" pattern="[0-9]{4,8}" maxlength="8" required autocomplete="new-password"></label>
<label>Kata sandi akun<input name="password" type="password" required autocomplete="current-password"></label>
</div>
@if($errors->any())<p class="field-error">{{ $errors->first() }}</p>@endif
<div class="form-actions"><button class="btn btn-primary">Simpan PIN</button></div></form></div>
@endsection
