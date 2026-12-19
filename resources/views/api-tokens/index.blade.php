@extends('layouts.app')
@section('title','Token API')
@section('crumb','Token API')
@section('content')
<div class="page-heading"><div><div class="eyebrow">INTEGRASI</div><h1>Token REST API</h1><p>Hubungkan R Kasir ke aplikasi lain. Token berlaku untuk outlet aktif dan bertindak atas nama akun Anda. Dokumentasi OpenAPI: <a href="{{ $specUrl }}" target="_blank">{{ $specUrl }}</a></p></div></div>
@if(session('success'))<div class="alert success">{{ session('success') }}</div>@endif
@if(session('new_token'))<div class="card form-card" style="border:2px solid #0f7a55"><b>Token baru (hanya tampil sekali)</b><input readonly onclick="this.select()" value="{{ session('new_token') }}" style="width:100%;margin-top:8px"><p class="muted">Pakai header <code>Authorization: Bearer {token}</code> ke {{ $baseUrl }}.</p></div>@endif
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<div class="card form-card"><h2>Buat token</h2>
<form method="post" action="{{ route('api-tokens.store') }}" class="form-grid" style="grid-template-columns:repeat(4,1fr);align-items:end">@csrf
<label>Nama<input name="name" required maxlength="80" value="{{ old('name') }}" placeholder="Mis. Website toko"></label>
<label>Akses<select name="scope"><option value="read">Baca saja</option><option value="write">Baca dan tulis</option></select></label>
<label>Batas per menit<input type="number" name="rate_limit_per_minute" min="10" max="600" value="{{ old('rate_limit_per_minute', 60) }}" required></label>
<label>Kedaluwarsa (hari, opsional)<input type="number" name="expires_in_days" min="1" max="730" value="{{ old('expires_in_days') }}"></label>
<div class="form-actions"><button class="btn btn-primary">Buat token</button></div></form>
<p class="muted">Token tulis membuat penjualan memakai shift kas terbuka milik akun Anda. Kirim header Idempotency-Key agar permintaan ulang tidak menggandakan transaksi.</p></div>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>NAMA</th><th>AWAL TOKEN</th><th>AKSES</th><th>AKUN</th><th>BATAS/MENIT</th><th>TERAKHIR DIPAKAI</th><th>STATUS</th><th></th></tr></thead><tbody>
@forelse($tokens as $token)
@php $active = ! $token->revoked_at && (! $token->expires_at || \Illuminate\Support\Carbon::parse($token->expires_at)->isFuture()); @endphp
<tr><td>{{ $token->name }}</td><td><code>{{ $token->token_prefix }}…</code></td><td>{{ $token->scope === 'write' ? 'Baca & tulis' : 'Baca' }}</td><td>{{ $token->user_name }}</td><td>{{ $token->rate_limit_per_minute }}</td><td>{{ $token->last_used_at ? \Illuminate\Support\Carbon::parse($token->last_used_at)->format('d M Y H:i') : '-' }}</td><td>{{ $token->revoked_at ? 'Dicabut' : ($active ? 'Aktif' : 'Kedaluwarsa') }}</td>
<td>@if($active)<form method="post" action="{{ route('api-tokens.revoke',$token->id) }}">@csrf @method('DELETE')<button class="btn btn-secondary">Cabut</button></form>@endif</td></tr>
@empty<tr><td colspan="8" class="muted">Belum ada token.</td></tr>@endforelse
</tbody></table></div></div>
@endsection
