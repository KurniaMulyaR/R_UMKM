@extends('layouts.platform')
@section('title', 'Peringatan otomatis')
@section('content')
<div class="page-heading"><div><div class="eyebrow">KESEHATAN</div><h1>Peringatan otomatis</h1><p>Diperiksa tiap jam: domain hampir habis, paket habis, antrean gagal, lonjakan kegagalan AI. Hilang sendiri bila masalah selesai.</p></div></div>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>JENIS</th><th>TOKO</th><th>PESAN</th><th>SEJAK</th></tr></thead><tbody>
@forelse($alerts as $a)<tr><td>{{ $a->kind }} @if($a->severity === 'danger')<b>(penting)</b>@endif</td><td>{{ $a->tenant_name ?? '—' }}</td><td>{{ $a->message }}</td><td>{{ $a->created_at }}</td></tr>
@empty<tr><td colspan="4">Tidak ada peringatan aktif.</td></tr>@endforelse
</tbody></table></div></div>
@endsection
