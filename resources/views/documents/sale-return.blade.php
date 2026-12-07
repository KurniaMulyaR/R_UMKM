@extends('documents.layout')
@section('title','Nota retur '.$number)
@section('doc_name','NOTA RETUR')
@section('body')
@php $rp = fn ($n) => 'Rp '.number_format((float) $n, 0, ',', '.'); $date = fn ($d) => \Illuminate\Support\Carbon::parse($d)->locale('id')->translatedFormat('d F Y'); $methods = ['cash' => 'Tunai', 'bank_transfer' => 'Transfer bank', 'qris_external' => 'QRIS']; @endphp
<section class="meta">
    <div><h3>Pelanggan</h3><b>{{ $sale->customer_name ?: 'Pelanggan umum' }}</b>@if($sale->customer_address)<div>{{ $sale->customer_address }}</div>@endif @if($sale->customer_phone)<div>{{ $sale->customer_phone }}</div>@endif</div>
    <div><h3>Rincian</h3><div>Tanggal retur: {{ $date($return->returned_at) }}</div><div>Ref. transaksi: {{ $sale->sale_number }}</div>@if($sale->invoice_number)<div>Invoice: {{ $sale->invoice_number }}</div>@endif<div>Alasan: {{ $return->reason }}</div></div>
</section>
<table><thead><tr><th>#</th><th>Barang</th><th class="num">Qty retur</th><th>Kondisi</th><th class="num">Harga</th><th class="num">Nilai retur</th></tr></thead><tbody>
@foreach($items as $i => $item)
    <tr><td>{{ $i + 1 }}</td><td>{{ $item->name_snapshot }}@if($item->sku_snapshot)<div class="note" style="margin:0">{{ $item->sku_snapshot }}</div>@endif</td>
        <td class="num">{{ rtrim(rtrim(number_format((float) $item->quantity, 4, ',', '.'), '0'), ',') }} {{ $item->unit_symbol }}</td><td>{{ $item->condition === 'damaged' ? 'Rusak' : 'Baik' }}</td>
        <td class="num">{{ $rp($item->unit_price) }}</td><td class="num">{{ $rp((float) $item->refund_amount + (float) ($item->tax_amount ?? 0)) }}</td></tr>
@endforeach
</tbody></table>
<table class="totals"><tbody>
    <tr class="grand"><td>Total retur</td><td class="num">{{ $rp($return->refund_total) }}</td></tr>
    @if((float) $return->receivable_reduction > 0)<tr><td>Mengurangi piutang</td><td class="num">{{ $rp($return->receivable_reduction) }}</td></tr>@endif
    @if((float) $return->cash_refund_amount > 0)<tr><td>Uang dikembalikan{{ $return->refund_method ? ' ('.($methods[$return->refund_method] ?? $return->refund_method).')' : '' }}</td><td class="num">{{ $rp($return->cash_refund_amount) }}</td></tr>@endif
</tbody></table>
<p class="note">Terbilang: <i>{{ $words }}</i></p>
<div class="sign"><div><span>Petugas</span></div><div></div><div><span>Pelanggan</span></div></div>
@endsection
