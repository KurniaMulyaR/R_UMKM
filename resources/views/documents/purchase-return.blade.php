@extends('documents.layout')
@section('title','Retur pembelian '.$number)
@section('doc_name','RETUR PEMBELIAN')
@section('body')
@php $rp = fn ($n) => 'Rp '.number_format((float) $n, 0, ',', '.'); $date = fn ($d) => \Illuminate\Support\Carbon::parse($d)->locale('id')->translatedFormat('d F Y'); @endphp
<section class="meta">
    <div><h3>Kepada pemasok</h3><b>{{ $return->supplier_name }}</b>@if($return->supplier_address)<div>{{ $return->supplier_address }}</div>@endif @if($return->supplier_phone)<div>{{ $return->supplier_phone }}</div>@endif</div>
    <div><h3>Rincian</h3><div>Tanggal retur: {{ $date($return->returned_at) }}</div><div>Tagihan: {{ $return->bill_number }}@if($return->supplier_invoice_number) (faktur pemasok {{ $return->supplier_invoice_number }})@endif</div><div>Alasan: {{ $return->reason }}</div></div>
</section>
<table><thead><tr><th>#</th><th>Barang</th><th class="num">Qty retur</th><th class="num">Harga beli</th><th class="num">Jumlah</th></tr></thead><tbody>
@foreach($items as $i => $item)
    <tr><td>{{ $i + 1 }}</td><td>{{ $item->name_snapshot }}</td><td class="num">{{ rtrim(rtrim(number_format((float) $item->quantity, 4, ',', '.'), '0'), ',') }}</td><td class="num">{{ $rp($item->unit_cost) }}</td><td class="num">{{ $rp($item->line_total) }}</td></tr>
@endforeach
</tbody></table>
<table class="totals"><tbody><tr class="grand"><td>Total retur</td><td class="num">{{ $rp($return->total) }}</td></tr></tbody></table>
<p class="note">Terbilang: <i>{{ $words }}</i></p>
<p class="note">Barang di atas dikembalikan kepada pemasok. Mohon dibuatkan nota kredit atau penggantian sesuai kesepakatan.</p>
<div class="sign"><div><span>Pengirim</span></div><div><span>Penerima (pemasok)</span></div><div><span>Mengetahui</span></div></div>
@endsection
