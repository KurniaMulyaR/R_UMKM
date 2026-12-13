@extends('layouts.app')
@section('title','Simulasi cicilan')
@section('crumb','Cicilan syariah')
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format((float) $n, 0, ',', '.'); @endphp
<div class="page-heading"><div><div class="eyebrow">CICILAN SYARIAH</div><h1>Simulasi cicilan</h1><p>Perkiraan cicilan per tenor. Angka ini sama dengan jadwal di akad bila pengajuan dibuat dengan harga dan uang muka yang sama.</p></div><a class="btn btn-secondary" href="{{ route('installments.index') }}">← Akad cicilan</a></div>
<form method="get" class="card form-card" style="margin-bottom:12px"><div class="form-grid"><label>Harga barang (Rp)<input type="number" name="price" min="0" step="any" value="{{ $price ?: '' }}"></label><label>Uang muka (Rp)<input type="number" name="down_payment" min="0" step="any" value="{{ $dp ?: '' }}"></label></div><div class="form-actions"><button class="btn btn-primary">Hitung</button></div></form>
@if($settings['schemes'] === [])<div class="alert">Belum ada tenor. Atur di <a href="{{ route('installments.settings') }}">Pengaturan cicilan</a>.</div>@endif
@if($rows)
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>TENOR</th><th>MARGIN / TAHUN</th><th>MARGIN TOTAL</th><th>TOTAL BAYAR</th><th>CICILAN / BULAN</th></tr></thead><tbody>
@foreach($rows as $row)<tr><td>{{ $row['months'] }} bulan</td><td>{{ rtrim(rtrim(number_format($row['rate'], 3, ',', '.'), '0'), ',') }}%</td><td>{{ $rp($row['margin']) }}</td><td>{{ $rp($row['total']) }}</td><td><b>{{ $rp($row['monthly']) }}</b></td></tr>@endforeach
</tbody></table></div></div>
<p class="muted" style="margin-top:8px">Pokok pembiayaan {{ $rp($price - $dp) }}. Margin tetap sepanjang tenor; keterlambatan tidak menambah margin.</p>
@endif
@endsection
