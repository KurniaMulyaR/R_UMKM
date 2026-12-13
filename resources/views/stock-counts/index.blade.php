@extends('layouts.app')
@section('title','Opname & transfer stok')
@section('crumb','Opname & transfer stok')
@section('content')
@php
    $rp = fn ($n) => ($n < 0 ? '− ' : '').'Rp '.number_format(abs($n), 0, ',', '.');
    $countLabels = ['submitted' => 'Menunggu persetujuan', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'draft' => 'Draf'];
    $transferLabels = ['in_transit' => 'Dalam perjalanan', 'received' => 'Diterima', 'cancelled' => 'Dibatalkan'];
    $activeTab = request()->query('tab') === 'transfers' ? 'transfers' : 'counts';
@endphp

<div class="page-heading">
    <div>
        <div class="eyebrow">PERSEDIAAN</div>
        <h1>Opname &amp; transfer stok</h1>
        <p>Kelola koreksi stok fisik dan perpindahan barang antar outlet dari satu tempat.</p>
    </div>
    @if($activeTab === 'transfers')
        <a class="btn btn-primary" href="{{ route('stock-transfers.create') }}">Transfer baru</a>
    @else
        <a class="btn btn-primary" href="{{ route('stock-counts.create') }}">Opname baru</a>
    @endif
</div>

<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:18px" role="tablist" aria-label="Pengelolaan stok">
    <a role="tab" aria-selected="{{ $activeTab === 'counts' ? 'true' : 'false' }}" class="btn {{ $activeTab === 'counts' ? 'btn-primary' : 'btn-secondary' }}" href="{{ route('stock-counts.index') }}">Opname stok</a>
    <a role="tab" aria-selected="{{ $activeTab === 'transfers' ? 'true' : 'false' }}" class="btn {{ $activeTab === 'transfers' ? 'btn-primary' : 'btn-secondary' }}" href="{{ route('stock-counts.index', ['tab' => 'transfers']) }}">Transfer antar outlet</a>
</div>

@if($activeTab === 'transfers')
    <div class="card section-card">
        <div class="section-title"><h2>Riwayat transfer</h2><p>Stok berkurang saat dikirim dan bertambah setelah diterima outlet tujuan.</p></div>
        <table class="table"><thead><tr><th>Nomor</th><th>Arah</th><th>Dari</th><th>Ke</th><th>Status</th><th>Nilai</th><th></th></tr></thead><tbody>
        @forelse($transfers as $transfer)
            <tr>
                <td>{{ $transfer->transfer_number }}</td>
                <td>{{ $transfer->from_outlet_id === request()->attributes->get('outlet')->id ? 'Keluar' : 'Masuk' }}</td>
                <td>{{ $transfer->from_name }}</td><td>{{ $transfer->to_name }}</td>
                <td>{{ $transferLabels[$transfer->status] ?? $transfer->status }}</td>
                <td>{{ $rp($transfer->total_value) }}</td>
                <td><a class="small-link" href="{{ route('stock-transfers.show', $transfer->id) }}">Lihat</a></td>
            </tr>
        @empty
            <tr><td colspan="7" class="muted">Belum ada transfer stok.</td></tr>
        @endforelse
        </tbody></table>
    </div>
@else
    <div class="card section-card">
        <div class="section-title"><h2>Riwayat opname</h2><p>Selisih fisik bisa menambah maupun mengurangi stok setelah disetujui.</p></div>
        <table class="table"><thead><tr><th>Nomor</th><th>Tanggal</th><th>Status</th><th>Produk dihitung</th><th>Produk selisih</th><th>Nilai selisih</th><th></th></tr></thead><tbody>
        @forelse($counts as $count)
            <tr>
                <td>{{ $count->count_number }}</td>
                <td>{{ \Illuminate\Support\Carbon::parse($count->created_at)->format('d/m/Y H:i') }}</td>
                <td>{{ $countLabels[$count->status] ?? $count->status }}</td>
                <td>{{ $count->item_count }}</td><td>{{ $count->variance_items }}</td><td>{{ $rp($count->variance_value) }}</td>
                <td><a class="small-link" href="{{ route('stock-counts.show', $count->id) }}">Lihat</a></td>
            </tr>
        @empty
            <tr><td colspan="7" class="muted">Belum ada opname.</td></tr>
        @endforelse
        </tbody></table>
    </div>
@endif
@endsection
