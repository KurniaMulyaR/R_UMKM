@extends('layouts.platform')
@section('title', 'Sebaran wilayah')
@section('content')
<div class="page-heading"><div><div class="eyebrow">ANALITIK</div><h1>Sebaran toko per provinsi</h1><p>Berdasarkan provinsi yang diisi pemilik di Pengaturan usaha. {{ $unset }} toko belum mengisi. Peta bergambar belum tersedia karena belum ada data batas wilayah.</p></div></div>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>PROVINSI</th><th>TOKO</th><th>BERBAYAR</th><th></th></tr></thead><tbody>
@forelse($rows as $r)<tr><td>{{ $r->province }}</td><td>{{ $r->total }}</td><td>{{ $r->paid }}</td><td><div style="background:#0f766e;height:10px;width:{{ max(2, (int) round($r->total / $max * 100)) }}%"></div></td></tr>@empty<tr><td colspan="4">Belum ada toko yang mengisi provinsi.</td></tr>@endforelse</tbody></table></div></div>
@endsection
