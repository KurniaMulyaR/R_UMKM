@extends('layouts.platform')
@section('title','Tim panel')
@section('content')
<div class="page-heading"><div><div class="eyebrow">PANEL MASTER</div><h1>Tim panel dan peran</h1><p>Peran menentukan area yang bisa dibuka. 2FA wajib untuk semua. Admin tanpa peran dianggap Super Admin.</p></div></div>
<div class="card section-card" style="margin-bottom:20px"><div class="table-wrap"><table><thead><tr><th>NAMA</th><th>PERAN</th><th>2FA</th><th></th></tr></thead><tbody>
@foreach($admins as $a)<tr><td>{{ $a->name }}<span class="td-sub">{{ $a->email ?: $a->phone }}</span></td>
<td><form method="post" action="{{ route('platform.staff.role', $a->id) }}" style="display:flex;gap:6px">@csrf @method('PATCH')<select name="platform_role">@foreach($roles as $k => $l)<option value="{{ $k }}" @selected(($a->platform_role ?: 'super_admin') === $k)>{{ $l }}</option>@endforeach</select><button class="btn btn-secondary">Simpan</button></form></td>
<td>{{ $a->two_factor_confirmed_at ? 'aktif' : 'belum' }}</td>
<td><form method="post" action="{{ route('platform.staff.reset2fa', $a->id) }}" onsubmit="return confirm('Reset 2FA akun ini?')">@csrf<button class="btn btn-secondary">Reset 2FA</button></form></td></tr>@endforeach</tbody></table></div></div>
<div class="card section-card"><h2>Area akses</h2><p>@foreach($areas as $k => $l){{ $l }}@if(! $loop->last) · @endif @endforeach</p>
<p class="optional">Dukungan: tiket dan komunitas (tulis), daftar toko dan kesehatan (baca). Keuangan: paket (tulis), daftar toko, analitik, kesehatan (baca). Analis: hanya grafik agregat. Read-only: semua area kecuali tim panel, hanya baca.</p></div>
@endsection
