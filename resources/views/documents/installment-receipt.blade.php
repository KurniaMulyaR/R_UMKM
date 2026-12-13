@extends('documents.layout')
@section('title','Kwitansi '.$number)
@section('doc_name','KWITANSI PEMBAYARAN CICILAN')
@section('body')
@php $rp = fn ($n) => 'Rp '.number_format((float) $n, 0, ',', '.'); @endphp
<section class="meta">
    <div><h3>Diterima dari</h3><b>{{ $customer->name }}</b></div>
    <div><h3>Rincian</h3><div>Akad: {{ $contract->contract_number }}</div><div>Tanggal: {{ \Illuminate\Support\Carbon::parse($payment->received_at)->locale('id')->translatedFormat('d F Y H:i') }}</div><div>Metode: {{ $methods[$payment->method] ?? $payment->method }}</div></div>
</section>
<table><tbody>
    <tr><td>@if($payment->kind === 'down_payment')Uang muka @elseif($payment->kind === 'settlement')Pelunasan dipercepat @else Cicilan ke-{{ $schedule->sequence ?? '' }}@if($schedule && (float) $schedule->paid_amount < (float) $schedule->amount - 0.004) (pembayaran sebagian)@endif @endif</td><td class="num">{{ $rp($payment->amount) }}</td></tr>
    @if((float) $payment->margin_discount > 0)<tr><td>Potongan margin pelunasan</td><td class="num">{{ $rp($payment->margin_discount) }}</td></tr>@endif
    @if((float) $payment->fine_amount > 0)<tr><td>Denda (dana sosial)</td><td class="num">{{ $rp($payment->fine_amount) }}</td></tr>@endif
</tbody></table>
<table class="totals"><tbody><tr class="grand"><td>Total diterima</td><td class="num">{{ $rp($payment->amount + $payment->fine_amount) }}</td></tr></tbody></table>
<p class="note">Terbilang: <i>{{ $words }}</i></p>
<div class="sign"><div><span>Penerima</span></div><div></div><div><span>Pembayar</span></div></div>
@endsection
