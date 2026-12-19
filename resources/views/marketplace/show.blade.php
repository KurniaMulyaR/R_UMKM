@extends('layouts.app')
@section('title',$channel->name)
@section('crumb')<a href="{{ route('marketplace.index') }}">Marketplace</a> <span>/</span> {{ $channel->name }}@endsection
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.'); @endphp
<div class="page-heading"><div><div class="eyebrow">MARKETPLACE</div><h1>{{ $channel->name }}</h1><p>Stok tampil di marketplace = stok pusat dikurangi buffer. Pesanan masuk menjadi piutang kanal sampai dana cair.</p></div></div>
@if(session('success'))<div class="alert success">{{ session('success') }}</div>@endif
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<div class="card form-card"><h2>Pengaturan</h2>
<form method="post" action="{{ route('marketplace.update', $channel->id) }}" class="form-grid" style="grid-template-columns:repeat(3,1fr);align-items:end">@csrf @method('PUT')
<label>Nama<input name="name" required maxlength="80" value="{{ old('name', $channel->name) }}"></label>
<label>Buffer stok<input type="number" name="stock_buffer" min="0" step="1" value="{{ old('stock_buffer', $channel->stock_buffer + 0) }}"></label>
<label>Markup harga (%)<input type="number" name="price_markup_percent" min="0" step="0.01" value="{{ old('price_markup_percent', $channel->price_markup_percent + 0) }}"></label>
<label>Komisi (%)<input type="number" name="commission_percent" min="0" step="0.01" value="{{ old('commission_percent', $channel->commission_percent + 0) }}"></label>
<label>Biaya layanan (%)<input type="number" name="service_fee_percent" min="0" step="0.01" value="{{ old('service_fee_percent', $channel->service_fee_percent + 0) }}"></label>
<label><input type="checkbox" name="is_active" value="1" @checked($channel->is_active)> Aktif</label>
<div class="form-actions"><button class="btn btn-primary">Simpan</button></div></form></div>

<div class="card section-card"><div style="padding:14px;display:flex;gap:8px;flex-wrap:wrap;align-items:center"><h2 style="margin:0;flex:1">Pemetaan produk ({{ $listings->count() }})</h2>
<form method="post" action="{{ route('marketplace.auto-map', $channel->id) }}">@csrf<button class="btn btn-secondary">Petakan otomatis lewat SKU @if($unmapped)({{ $unmapped }} belum)@endif</button></form>
<form method="post" action="{{ route('marketplace.export', $channel->id) }}">@csrf<button class="btn btn-primary">Ekspor stok &amp; harga (CSV)</button></form></div>
<form method="post" action="{{ route('marketplace.listings.store', $channel->id) }}" class="form-grid" style="grid-template-columns:repeat(6,1fr);align-items:end;padding:0 14px 14px">@csrf
<label>SKU internal<input name="internal_sku" required maxlength="80"></label><label>SKU kanal<input name="external_sku" required maxlength="120"></label><label>ID item<input name="external_item_id" maxlength="120"></label>
<label>Harga kanal<input type="number" name="channel_price" min="0" step="1" placeholder="Otomatis"></label><label>Buffer khusus<input type="number" name="buffer_override" min="0" step="1"></label><div class="form-actions"><button class="btn btn-secondary">Tambah</button></div></form>
<div class="table-wrap"><table><thead><tr><th>PRODUK</th><th>SKU KANAL</th><th class="text-right">STOK TAMPIL</th><th class="text-right">HARGA</th><th>SINKRON</th><th></th></tr></thead><tbody>
@forelse($listings as $listing)<tr><td>{{ $listing->product_name }}@if($listing->variant_name && $listing->variant_name !== 'Default') <span class="muted">({{ $listing->variant_name }})</span>@endif</td><td>{{ $listing->external_sku }}</td><td class="text-right">{{ $listing->available + 0 }}</td><td class="text-right">{{ $listing->price !== null ? $rp($listing->price) : '-' }}</td>
<td>@if($listing->dirty)<span style="color:#b26a00">Perlu ekspor</span>@else Sudah {{ \Illuminate\Support\Carbon::parse($listing->last_synced_at)->format('d M H:i') }}@endif</td>
<td><form method="post" action="{{ route('marketplace.listings.destroy', [$channel->id, $listing->id]) }}">@csrf @method('DELETE')<button class="btn btn-secondary">Hapus</button></form></td></tr>
@empty<tr><td colspan="6" class="muted">Belum ada produk yang dipetakan.</td></tr>@endforelse</tbody></table></div></div>

<div class="card form-card" style="margin-top:12px"><h2>Impor pesanan (CSV)</h2>
<form method="post" action="{{ route('marketplace.orders.import', $channel->id) }}" enctype="multipart/form-data" style="display:flex;gap:10px;align-items:end">@csrf<label>File<input type="file" name="file" accept=".csv,.txt" required></label><button class="btn btn-primary">Impor</button></form>
<p class="muted">Kolom: <code>order_id, sku, qty, price</code>; opsional <code>buyer, address, tracking, shipping_fee, platform_fee</code>. Pesanan yang sama diimpor ulang akan dilewati. Dibutuhkan shift kas terbuka di outlet ini; stok boleh minus bila pesanan terlanjur masuk.</p></div>
<div class="card section-card"><h2 style="padding:14px 14px 0">Pesanan terbaru</h2><div class="table-wrap"><table><thead><tr><th>PESANAN</th><th>PEMBELI</th><th>RESI</th><th class="text-right">TAGIHAN</th><th class="text-right">BIAYA</th><th>STATUS</th><th>PENCAIRAN</th></tr></thead><tbody>
@forelse($orders as $order)@php $due = max(0, (float) $order->grand_total - (float) $order->returned_total - (float) $order->paid_total); $cancelled = $order->sale_status === 'voided'; @endphp
<tr><td>#{{ $order->external_order_id }}<br><a class="small-link" href="{{ route('sales.show', $order->sale_id) }}">{{ $order->sale_number }}</a> · <a class="small-link" target="_blank" href="{{ route('documents.delivery-note', $order->sale_id) }}">Surat jalan</a></td><td>{{ $order->buyer_name ?: '-' }}</td><td>{{ $order->tracking_number ?: '-' }}</td><td class="text-right">{{ $rp($order->grand_total) }}</td><td class="text-right">{{ $rp($order->platform_fee) }}</td>
<td>{{ $cancelled ? 'Dibatalkan' : ($order->settled_at ? 'Dana cair' : 'Menunggu dana') }}</td>
<td>@if(! $cancelled && ! $order->settled_at && $due > 0)<form method="post" action="{{ route('marketplace.orders.settle', [$channel->id, $order->id]) }}" style="display:flex;gap:6px">@csrf<input type="number" name="received" min="0" max="{{ $due }}" step="1" required placeholder="Dana diterima" style="width:130px"><button class="btn btn-secondary">Catat</button></form>@elseif($order->settled_at){{ $rp($order->settled_amount) }}@endif</td></tr>
@empty<tr><td colspan="7" class="muted">Belum ada pesanan.</td></tr>@endforelse</tbody></table></div></div>
<div class="card section-card" style="margin-top:12px"><h2 style="padding:14px 14px 0">Log sinkron</h2><div class="table-wrap"><table><tbody>
@forelse($logs as $log)<tr><td>{{ \Illuminate\Support\Carbon::parse($log->created_at)->format('d M H:i') }}</td><td>{{ $log->status === 'ok' ? 'OK' : 'Peringatan' }}</td><td>{{ $log->message }}@if($log->context)<br><span class="muted">{{ implode(' | ', array_slice(json_decode($log->context, true)['failed'] ?? [], 0, 5)) }}</span>@endif</td></tr>
@empty<tr><td class="muted">Belum ada aktivitas.</td></tr>@endforelse</tbody></table></div></div>
@endsection
