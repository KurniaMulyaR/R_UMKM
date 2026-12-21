@extends('layouts.platform')
@section('title','Log aktivitas toko')
@section('content')
<div class="page-heading"><div><div class="eyebrow">PANEL MASTER</div><h1>Log aktivitas toko</h1><p>Aksi, toko, pelaku, dan waktu. Isi perubahan tidak ditampilkan.</p></div></div>
<form method="get" class="card form-card" style="margin-bottom:14px"><label>Cari aksi<input name="q" value="{{ $filter }}" placeholder="mis. void, price, stock"></label><div class="form-actions"><button class="btn btn-secondary">Cari</button></div></form>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>WAKTU</th><th>AKSI</th><th>TOKO</th><th>PELAKU</th><th>IP</th></tr></thead><tbody>
@forelse($logs as $l)<tr><td>{{ \Illuminate\Support\Carbon::parse($l->occurred_at)->format('d M Y H:i') }}</td><td>{{ $l->action }}</td><td>{{ $l->tenant }}</td><td>{{ $l->actor }}</td><td>{{ $l->ip_address }}</td></tr>@empty<tr><td colspan="5">Belum ada.</td></tr>@endforelse</tbody></table></div></div>
@endsection
