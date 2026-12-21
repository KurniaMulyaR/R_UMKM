@extends('layouts.platform')
@section('title','Kesehatan toko')
@section('content')
<div class="page-heading"><div><div class="eyebrow">PANEL MASTER</div><h1>Kesehatan toko</h1><p>Skor 0-100: frekuensi pakai 40, kerapian data 25, tiket terbuka 20, keterlambatan bayar 15. Metadata saja.</p></div></div>
<div class="card section-card" style="margin-bottom:20px"><h2>Daftar tindak lanjut ({{ $atRisk->count() }} toko berisiko churn)</h2><div class="table-wrap"><table><thead><tr><th>TOKO</th><th>SKOR</th><th>HARI AKTIF 30D</th><th>TERAKHIR TRANSAKSI</th></tr></thead><tbody>
@forelse($atRisk as $r)<tr><td><a href="{{ route('platform.tenants.show', $r['id']) }}">{{ $r['name'] }}</a></td><td>{{ $r['score'] }}</td><td>{{ $r['active_days'] }}</td><td>{{ $r['idle_days'] === null ? 'belum pernah' : $r['idle_days'].' hari lalu' }}</td></tr>@empty<tr><td colspan="4">Tidak ada.</td></tr>@endforelse</tbody></table></div></div>
<div class="card section-card"><h2>Semua toko aktif</h2><div class="table-wrap"><table><thead><tr><th>TOKO</th><th>PAKET</th><th>SKOR</th><th>TIKET TERBUKA</th><th>TELAT BAYAR</th></tr></thead><tbody>
@foreach($rows as $r)<tr><td>{{ $r['name'] }}</td><td>{{ $r['plan'] }}</td><td>{{ $r['score'] }}</td><td>{{ $r['open_tickets'] }}</td><td>{{ $r['late'] ? 'ya' : '-' }}</td></tr>@endforeach</tbody></table></div></div>
@endsection
