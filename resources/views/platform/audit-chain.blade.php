@extends('layouts.platform')
@section('title', 'Rantai audit')
@section('content')
<div class="page-heading"><div><div class="eyebrow">KEAMANAN</div><h1>Rantai audit panel master</h1>
<p>@if($check['ok'])Rantai utuh: {{ $check['rows'] }} baris terverifikasi.@else<b>Rantai putus di baris #{{ $check['broken_at'] }}</b>: ada baris yang diubah atau dihapus.@endif</p></div></div>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>#</th><th>WAKTU</th><th>AKSI</th><th>PELAKU</th><th>TOKO</th><th>RINCIAN</th></tr></thead><tbody>
@forelse($rows as $r)<tr><td>{{ $r->id }}</td><td>{{ $r->occurred_at }}</td><td>{{ $r->action }}</td><td>{{ $r->actor ?? '—' }}</td><td>{{ $r->tenant ?? '—' }}</td><td>{{ $r->detail }}</td></tr>
@empty<tr><td colspan="6">Belum ada catatan.</td></tr>@endforelse
</tbody></table></div></div>
@endsection
