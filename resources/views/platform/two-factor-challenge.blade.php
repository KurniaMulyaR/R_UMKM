@extends('layouts.platform')
@section('title','Verifikasi 2FA')
@section('content')
<div class="page-heading"><div><div class="eyebrow">KEAMANAN</div><h1>Verifikasi dua langkah</h1></div></div>
<div class="card form-card"><form method="post" action="{{ route('platform.2fa.verify') }}">@csrf<label>Kode 6 digit atau kode pemulihan<input name="code" required maxlength="20" autocomplete="one-time-code" autofocus></label><div class="form-actions"><button class="btn btn-primary">Verifikasi</button></div></form></div>
@endsection
