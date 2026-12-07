@extends('documents.layout')
@section('title','Penawaran '.$number)
@section('doc_name','PENAWARAN HARGA')
@section('body')
@php $rp = fn ($n) => 'Rp '.number_format((float) $n, 0, ',', '.'); $date = fn ($d) => \Illuminate\Support\Carbon::parse($d)->locale('id')->translatedFormat('d F Y'); @endphp
<section class="meta">
    <div><h3>Kepada</h3><b>{{ $quotation->customer_name ?: '-' }}</b>@if($quotation->customer_address)<div>{{ $quotation->customer_address }}</div>@endif @if($quotation->customer_phone)<div>{{ $quotation->customer_phone }}</div>@endif</div>
    <div><h3>Rincian</h3><div>Tanggal: {{ $date($quotation->quotation_date) }}</div><div>Berlaku sampai: {{ $date($quotation->valid_until) }}</div></div>
</section>
<table><thead><tr><th>#</th><th>Barang / jasa</th><th class="num">Qty</th><th class="num">Harga</th><th class="num">Jumlah</th></tr></thead><tbody>
@foreach($items as $i => $item)
    <tr><td>{{ $i + 1 }}</td><td>{{ $item->name_snapshot }}@if($item->sku_snapshot)<div class="note" style="margin:0">{{ $item->sku_snapshot }}</div>@endif</td>
        <td class="num">{{ rtrim(rtrim(number_format((float) $item->quantity, 4, ',', '.'), '0'), ',') }} {{ $item->unit_symbol }}</td><td class="num">{{ $rp($item->unit_price) }}</td><td class="num">{{ $rp($item->line_total) }}</td></tr>
@endforeach
</tbody></table>
<table class="totals"><tbody>
    <tr><td>Subtotal</td><td class="num">{{ $rp($quotation->subtotal) }}</td></tr>
    @if((float) $quotation->discount_total > 0)<tr><td>Diskon</td><td class="num">− {{ $rp($quotation->discount_total) }}</td></tr>@endif
    <tr class="grand"><td>Total</td><td class="num">{{ $rp($quotation->grand_total) }}</td></tr>
</tbody></table>
<p class="note">Terbilang: <i>{{ $words }}</i></p>
@if($quotation->notes)<p class="note">Catatan: {{ $quotation->notes }}</p>@endif
@if($quotation->terms)<p class="note">Syarat & ketentuan: {{ $quotation->terms }}</p>@endif
<p class="note">Harga belum termasuk PPN kecuali disebutkan lain. Penawaran ini berlaku sampai {{ $date($quotation->valid_until) }}.</p>
<div class="sign"><div><span>Hormat kami</span></div><div></div><div><span>Disetujui pelanggan</span></div></div>
@endsection
