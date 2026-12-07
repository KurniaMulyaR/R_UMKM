@extends('layouts.app')
@section('title','Paket / kit')
@section('crumb','Paket / kit')
@section('content')
<div class="page-heading"><div><div class="eyebrow">DATA USAHA</div><h1>Paket / kit</h1><p>Satu produk jual yang terdiri dari beberapa produk stok, misalnya hampers atau paket sembako. Kit tidak punya stok sendiri: menjualnya memotong stok komponen.</p></div><a class="btn btn-primary" href="{{ route('kits.create') }}">Paket baru</a></div>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>PAKET</th><th>KOMPONEN</th><th>BISA DIRAKIT</th><th>HARGA</th><th>MODAL</th></tr></thead><tbody>
@forelse($kits as $kit)
<tr><td><a class="td-main" href="{{ route('kits.edit', $kit->id) }}">{{ $kit->name }}</a><div class="muted">{{ $kit->sku }}</div></td>
<td>@foreach($kit->components as $line){{ $line->name }} × {{ rtrim(rtrim(number_format($line->quantity, 4, ',', '.'), '0'), ',') }}@if(! $loop->last), @endif @endforeach</td>
<td>{{ $kit->available }} paket</td><td>Rp {{ number_format($kit->price, 0, ',', '.') }}</td><td>Rp {{ number_format($kit->cost, 0, ',', '.') }}</td></tr>
@empty
<tr><td colspan="5"><div class="empty-state"><b>Belum ada paket</b><span>Buat paket pertama dari produk yang sudah ada di stok.</span></div></td></tr>
@endforelse
</tbody></table></div></div>
@endsection
