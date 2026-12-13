@extends('documents.layout')
@section('title','Akad '.$number)
@section('doc_name','AKAD JUAL BELI MURABAHAH (CICILAN)')
@section('body')
@php $rp = fn ($n) => 'Rp '.number_format((float) $n, 0, ',', '.'); $d = fn ($v) => \Illuminate\Support\Carbon::parse($v)->locale('id')->translatedFormat('d F Y'); @endphp
<section class="meta">
    <div><h3>Pembeli</h3><b>{{ $customer->name }}</b>@if($customer->address)<div>{{ $customer->address }}</div>@endif @if($customer->phone)<div>{{ $customer->phone }}</div>@endif @if($contract->guarantor)<div>Penjamin / jaminan: {{ $contract->guarantor }}</div>@endif</div>
    <div><h3>Rincian akad</h3><div>Tenor: {{ $contract->tenor_months }} bulan</div><div>Cicilan pertama: {{ $d($contract->first_due_date) }}</div></div>
</section>
<table><thead><tr><th>#</th><th>Barang</th><th class="num">Jumlah</th><th class="num">Harga pokok</th><th class="num">Total</th></tr></thead><tbody>
@foreach($items as $i => $item)<tr><td>{{ $i + 1 }}</td><td>{{ $item->name_snapshot }}</td><td class="num">{{ rtrim(rtrim(number_format((float) $item->quantity, 4, ',', '.'), '0'), ',') }}</td><td class="num">{{ $rp($item->unit_price) }}</td><td class="num">{{ $rp($item->line_total) }}</td></tr>@endforeach
</tbody></table>
<table class="totals"><tbody>
    <tr><td>Harga pokok barang</td><td class="num">{{ $rp($contract->cash_price) }}</td></tr>
    <tr><td>Margin disepakati (tetap)</td><td class="num">{{ $rp($contract->margin_total) }}</td></tr>
    <tr><td>Harga jual</td><td class="num">{{ $rp($contract->cash_price + $contract->margin_total) }}</td></tr>
    <tr><td>Uang muka</td><td class="num">− {{ $rp($contract->down_payment) }}</td></tr>
    <tr class="grand"><td>Sisa dibayar secara cicilan</td><td class="num">{{ $rp($contract->total_payable) }}</td></tr>
</tbody></table>
<h3>Jadwal cicilan</h3>
<table><thead><tr><th>#</th><th>Jatuh tempo</th><th class="num">Pokok</th><th class="num">Margin</th><th class="num">Cicilan</th></tr></thead><tbody>
@foreach($schedules as $row)<tr><td>{{ $row->sequence }}</td><td>{{ $d($row->due_date) }}</td><td class="num">{{ $rp($row->principal_amount) }}</td><td class="num">{{ $rp($row->margin_amount) }}</td><td class="num">{{ $rp($row->amount) }}</td></tr>@endforeach
</tbody></table>
<p class="note">Klausul: (1) Penjual menjual dan pembeli membeli barang di atas dengan harga jual yang disepakati, dibayar secara angsuran sesuai jadwal. (2) Margin ditetapkan sekali pada akad ini dan tidak berubah; keterlambatan tidak menambah margin atau bunga. (3) @if($settings['fine_enabled'])Denda sebesar {{ $rp($settings['fine_amount']) }} per cicilan hanya dapat dikenakan pada pembeli yang mampu tetapi sengaja menunda pembayaran, dan dananya disalurkan sebagai dana sosial, bukan pendapatan penjual.@else Tidak ada denda keterlambatan.@endif (4) Pembeli yang tidak mampu membayar karena kesulitan nyata dapat meminta penjadwalan ulang tanpa denda. (5) Pelunasan lebih awal diperbolehkan@if($settings['early_discount_percent'] > 0) dengan potongan {{ rtrim(rtrim(number_format($settings['early_discount_percent'], 2, ',', '.'), '0'), ',') }}% dari sisa margin@endif.</p>
<p class="note">Dokumen ini alat bantu pencatatan, bukan sertifikasi syariah. Struktur akad sebaiknya ditinjau ustadz atau konsultan syariah.</p>
<div class="sign"><div><span>Penjual</span></div><div></div><div><span>Pembeli</span></div></div>
@endsection
