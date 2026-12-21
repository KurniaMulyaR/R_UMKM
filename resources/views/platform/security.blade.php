@extends('layouts.platform')
@section('title','Log keamanan')
@section('content')
<div class="page-heading"><div><div class="eyebrow">PANEL MASTER</div><h1>Log keamanan</h1><p>Gagal login, aktivasi dan kegagalan 2FA. Dasar investigasi login mencurigakan.</p></div></div>
@if($suspicious->isNotEmpty())<div class="alert error"><div><b>Mencurigakan (5 gagal atau lebih dalam 15 menit):</b><ul>@foreach($suspicious as $s)<li>{{ $s->identity }} · {{ $s->total }}x · {{ $s->ip }}</li>@endforeach</ul></div></div>@endif
<form method="get" class="card form-card" style="margin-bottom:14px"><label>Jenis<select name="event"><option value="">Semua</option>@foreach(['login_failed','2fa_failed','2fa_enabled','2fa_setup_failed','2fa_recovery_used'] as $e)<option value="{{ $e }}" @selected($event === $e)>{{ $e }}</option>@endforeach</select></label><div class="form-actions"><button class="btn btn-secondary">Terapkan</button></div></form>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>WAKTU</th><th>KEJADIAN</th><th>AKUN</th><th>IP</th></tr></thead><tbody>
@forelse($events as $e)<tr><td>{{ \Illuminate\Support\Carbon::parse($e->occurred_at)->format('d M Y H:i') }}</td><td>{{ $e->event }}</td><td>{{ $e->identity }}</td><td>{{ $e->ip_address }}</td></tr>@empty<tr><td colspan="4">Belum ada.</td></tr>@endforelse</tbody></table></div></div>
@endsection
