@extends('documents.layout')
@section('title','Sewa '.$number)
@section('doc_name','BUKTI SEWA ALAT')
@section('body')
@php $rp = fn ($n) => 'Rp '.number_format((float) $n, 0, ',', '.'); $dt = fn ($d) => \Illuminate\Support\Carbon::parse($d)->locale('id')->translatedFormat('d F Y H:i'); @endphp
<section class="meta">
    <div><h3>Peminjam</h3><b>{{ $rental->renter_name }}</b>@if($rental->renter_phone)<div>{{ $rental->renter_phone }}</div>@endif @if($rental->collateral)<div>Jaminan: {{ $rental->collateral }}</div>@endif</div>
    <div><h3>Rincian</h3><div>Ambil: {{ $dt($rental->starts_at) }}</div><div>Kembali: {{ $dt($rental->due_at) }}</div>@if($rental->returned_at)<div>Dikembalikan: {{ $dt($rental->returned_at) }}</div>@endif</div>
</section>
<table><thead><tr><th>#</th><th>Alat</th><th>Unit</th><th class="num">Tarif</th><th class="num">Jumlah</th><th class="num">Biaya</th><th class="num">Deposit</th></tr></thead><tbody>
@foreach($lines as $i => $line)
<tr><td>{{ $i + 1 }}</td><td>{{ $line->item_name }}</td><td>{{ $line->unit_code }}</td><td class="num">{{ $rp($line->rate) }}</td><td class="num">{{ $line->periods }}</td><td class="num">{{ $rp($line->line_fee) }}</td><td class="num">{{ $rp($line->deposit_amount) }}</td></tr>
@endforeach
</tbody></table>
<table class="totals"><tbody>
    <tr><td>Biaya sewa</td><td class="num">{{ $rp($rental->rental_fee) }}</td></tr>
    <tr><td>Deposit</td><td class="num">{{ $rp($rental->deposit_held) }}</td></tr>
    @if($rental->status === 'completed')
    <tr><td>Denda terlambat</td><td class="num">{{ $rp($rental->late_fee) }}</td></tr>
    <tr><td>Biaya kondisi / ganti rugi</td><td class="num">{{ $rp($rental->condition_charges) }}</td></tr>
    <tr><td>Deposit dikembalikan</td><td class="num">{{ $rp($rental->deposit_refunded) }}</td></tr>
    <tr><td>Kekurangan dibayar</td><td class="num">{{ $rp($rental->extra_collected) }}</td></tr>
    @else
    <tr class="grand"><td>Dibayar saat ambil</td><td class="num">{{ $rp($rental->rental_fee + $rental->deposit_held) }}</td></tr>
    @endif
</tbody></table>
@if($rental->pickup_condition_note)<p class="note">Kondisi saat diserahkan: {{ $rental->pickup_condition_note }}</p>@endif
<p class="note">Keterlambatan, kerusakan, kehilangan, atau alat kotor/tidak lengkap dikenakan biaya sesuai aturan tiap alat dan dipotong dari deposit.</p>
<div class="sign"><div><span>Petugas</span></div><div></div><div><span>Peminjam</span></div></div>
@endsection
