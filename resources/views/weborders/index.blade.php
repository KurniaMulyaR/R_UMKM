@extends('layouts.app')
@section('title','Pesanan dari toko online')
@section('crumb','Pesanan toko online')
@section('content')
<div class="page-heading"><div><div class="eyebrow">TOKO ONLINE</div><h1>Pesanan dari toko online</h1><p>Pesanan dari keranjang halaman toko. {{ $newCount }} pesanan baru menunggu konfirmasi.</p></div>
    <form method="get"><select name="status" onchange="this.form.submit()">@foreach(['active' => 'Perlu ditangani', 'all' => 'Semua'] + $statuses as $k => $l)<option value="{{ $k }}" @selected($status === $k)>{{ $l }}</option>@endforeach</select></form></div>
@if($errors->any())<div class="alert">{{ $errors->first() }}</div>@endif
@forelse($orders as $o)
<div class="card form-card" style="margin-bottom:14px"><b>{{ $o->number }}</b> · {{ $statuses[$o->status] }}@if($o->paid_at) · <b>Lunas QRIS</b>@endif · {{ \Illuminate\Support\Carbon::parse($o->created_at)->timezone($tenant->timezone ?? 'Asia/Jakarta')->format('d M Y H:i') }}
    <p style="margin:6px 0">{{ $o->customer_name }} · <a href="https://wa.me/{{ $o->customer_phone }}?text={{ rawurlencode('Halo '.$o->customer_name.', pesanan '.$o->number.' kami konfirmasi.') }}" target="_blank" rel="noopener">{{ $o->customer_phone }}</a>@if($o->note)<br><small>Catatan: {{ $o->note }}</small>@endif</p>
    <ul style="margin:6px 0">@foreach($items[$o->id] ?? [] as $i)<li>{{ $i->quantity }} x {{ $i->name }} — Rp {{ number_format($i->line_total, 0, ',', '.') }}</li>@endforeach</ul>
    <b>Total Rp {{ number_format($o->total, 0, ',', '.') }}</b>
    @if($o->sale_id)<p style="margin:8px 0 0">Sudah jadi penjualan: <a href="{{ route('sales.show', $o->sale_id) }}">lihat transaksi</a></p>
    @elseif(in_array($o->status, ['confirmed', 'ready'], true))
    <form method="post" action="{{ route('weborders.convert', $o->id) }}" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px;align-items:center">@csrf
        <select name="method" aria-label="Metode bayar"><option value="cash">Tunai</option><option value="bank_transfer">Transfer bank</option><option value="qris_external">QRIS</option></select>
        <input type="number" name="cash_received" min="0" step="any" value="{{ $o->total }}" aria-label="Uang tunai diterima" title="Uang tunai diterima (hanya untuk tunai)">
        <button class="btn btn-primary" onclick="return confirm('Jadikan penjualan? Stok berkurang dan jurnal dibuat. Perlu shift kasir terbuka.')">Jadikan penjualan</button></form>
    @endif
    @if(\App\Support\WebOrders::refundableCharge($o) && in_array($currentRole->key, ['owner', 'manager'], true))
    <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px">
        <form method="post" action="{{ route('weborders.refund', $o->id) }}">@csrf<button class="btn btn-secondary" onclick="return confirm('Kembalikan dana QRIS penuh ke pembeli dan batalkan pesanan?')">Refund QRIS</button></form>
        <form method="post" action="{{ route('weborders.refund.manual', $o->id) }}">@csrf<button class="btn btn-secondary" onclick="return confirm('Yakin dana sudah dikembalikan lewat dashboard Xendit atau cara lain?')">Sudah dikembalikan manual</button></form>
    </div>@endif
    @if($next[$o->status])
    <form method="post" action="{{ route('weborders.update', $o->id) }}" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px">@csrf @method('PUT')
        <input name="owner_note" maxlength="300" placeholder="Catatan untuk internal" value="{{ $o->owner_note }}">
        @foreach($next[$o->status] as $to)<button class="btn {{ $to === 'cancelled' ? 'btn-secondary' : 'btn-primary' }}" name="status" value="{{ $to }}" @if($to === 'cancelled') onclick="return confirm('Batalkan pesanan ini?')" @endif>{{ ['confirmed' => 'Konfirmasi', 'ready' => 'Siap', 'done' => 'Selesai', 'cancelled' => 'Batalkan'][$to] }}</button>@endforeach</form>
    @endif</div>
@empty<div class="card"><div class="empty-state"><b>Belum ada pesanan</b></div></div>@endforelse
{{ $orders->links() }}
@endsection
