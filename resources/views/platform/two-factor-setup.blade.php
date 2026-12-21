@extends('layouts.platform')
@section('title','Autentikasi dua langkah')
@section('content')
<div class="page-heading"><div><div class="eyebrow">KEAMANAN</div><h1>Autentikasi dua langkah (2FA)</h1></div></div>
@if($codes)<div class="card form-card"><h2>Kode pemulihan</h2><p>Simpan sekarang; tidak akan ditampilkan lagi. Tiap kode sekali pakai.</p><pre>{{ implode("\n", $codes) }}</pre><a class="btn btn-primary" href="{{ route('platform.dashboard') }}">Lanjut ke panel</a></div>
@elseif($confirmed)<div class="card form-card"><p>2FA aktif untuk akun Anda.</p><a class="btn btn-primary" href="{{ route('platform.dashboard') }}">Ke panel</a></div>
@else<div class="card form-card"><p>Tambahkan akun ke aplikasi authenticator (Google Authenticator, Authy, dsb) dengan kunci berikut, lalu masukkan kode 6 digit.</p>
    <p>Kunci: <code>{{ $secret }}</code></p><p class="optional">URI: <code style="word-break:break-all">{{ $uri }}</code></p>
    <form method="post" action="{{ route('platform.2fa.confirm') }}">@csrf<label>Kode 6 digit<input name="code" required inputmode="numeric" maxlength="10" autocomplete="one-time-code"></label><div class="form-actions"><button class="btn btn-primary">Aktifkan</button></div></form></div>@endif
@endsection
