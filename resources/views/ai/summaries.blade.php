@extends('layouts.app')
@section('title','Ringkasan otomatis')
@section('crumb','Asisten AI')
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.'); @endphp
<div class="page-heading"><div><div class="eyebrow">ASISTEN AI</div><h1>Ringkasan otomatis</h1><p>Ringkasan harian dan mingguan dibuat otomatis bila diaktifkan di Pengaturan. Angka dihitung dari laporan; AI hanya merangkai kalimat.</p></div>
    <a class="btn btn-secondary" href="{{ route('ai.index') }}">Kembali</a></div>
@forelse($summaries as $item)
    @php $from = \Illuminate\Support\Carbon::parse($item->period_from); $to = \Illuminate\Support\Carbon::parse($item->period_to); $f = $item->figures; @endphp
    <div class="card section-card">
        <div class="muted">{{ \App\Support\AiSummary::KINDS[$item->kind] ?? $item->kind }} · {{ \App\Support\AiSummary::periodLabel($item->kind, $from, $to) }} · {{ $item->source === 'ai' ? 'disusun AI' : 'teks otomatis' }}</div>
        <div style="white-space:pre-wrap;margin:8px 0">{{ $item->content }}</div>
        @if(isset($f['current']))
            <div class="table-wrap"><table><tbody>
                <tr><td>Omzet bersih</td><td class="money text-right">{{ $rp($f['current']['revenue']) }}</td></tr>
                <tr><td>Transaksi</td><td class="text-right">{{ $f['current']['transactions'] }}</td></tr>
                <tr><td>Untung kotor</td><td class="money text-right">{{ $rp($f['current']['gross_profit']) }}</td></tr>
                <tr><td>Stok menipis</td><td class="text-right">{{ $f['low_stock']['count'] }} produk</td></tr>
            </tbody></table></div>
            <p class="muted">Sumber: <a href="{{ route('sales.index', ['from' => $item->period_from, 'to' => $item->period_to]) }}">Penjualan</a> · <a href="{{ route('reports.profit-loss', ['from' => $item->period_from, 'to' => $item->period_to]) }}">Laba rugi</a> · <a href="{{ route('products.index') }}">Produk &amp; stok</a></p>
        @endif
    </div>
@empty
    <div class="card section-card"><p class="muted">Belum ada ringkasan. Aktifkan ringkasan harian atau mingguan di Pengaturan (khusus pemilik). Ringkasan hanya dibuat bila ada transaksi pada periodenya atau ada stok menipis.</p></div>
@endforelse
@endsection
