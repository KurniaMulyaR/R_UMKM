@extends('layouts.app')
@section('title', $quotation->quotation_number)
@section('crumb','Penawaran harga')
@section('content')
@php
    $labels = ['draft' => 'Draf', 'sent' => 'Terkirim', 'accepted' => 'Diterima', 'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan', 'converted' => 'Jadi penjualan'];
    $rp = fn ($n) => 'Rp '.number_format((float) $n, 0, ',', '.');
    $canConvert = in_array($quotation->status, ['draft', 'sent', 'accepted'], true);
@endphp
<div class="page-heading"><div><div class="eyebrow">PENAWARAN HARGA</div><h1>{{ $quotation->quotation_number }}</h1>
<p>{{ $labels[$quotation->status] ?? $quotation->status }}@if($quotation->is_expired) · sudah kedaluwarsa @endif · berlaku sampai {{ \Illuminate\Support\Carbon::parse($quotation->valid_until)->format('d/m/Y') }}</p></div>
<div style="display:flex;gap:8px;flex-wrap:wrap">@if(in_array($quotation->status, ['draft', 'sent'], true))<a class="btn btn-secondary" href="{{ route('quotations.edit', $quotation->id) }}">Ubah</a>@endif
@if($quotation->status !== 'cancelled')<a class="btn btn-secondary" target="_blank" href="{{ route('quotations.print', $quotation->id) }}">Cetak</a>@endif<a class="btn btn-secondary" href="{{ route('quotations.index') }}">← Kembali</a></div></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<div class="card section-card" style="padding:16px;margin-bottom:12px"><b>{{ $quotation->customer_name ?: 'Tanpa nama pelanggan' }}</b>@if($quotation->customer_address)<div class="muted">{{ $quotation->customer_address }}</div>@endif @if($quotation->customer_phone)<div class="muted">{{ $quotation->customer_phone }}</div>@endif
@if($quotation->decision_reason)<div style="margin-top:8px">Alasan: {{ $quotation->decision_reason }}</div>@endif
@if($sale)<div style="margin-top:8px">Sudah menjadi penjualan <a href="{{ route('sales.show', $sale->id) }}">{{ $sale->sale_number }}</a>.</div>@endif</div>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>BARANG</th><th>JUMLAH</th><th>HARGA</th><th>JUMLAH HARGA</th></tr></thead><tbody>
@foreach($items as $item)
<tr><td>{{ $item->name_snapshot }}<div class="muted">{{ $item->sku_snapshot }}</div></td><td>{{ rtrim(rtrim(number_format((float) $item->quantity, 4, ',', '.'), '0'), ',') }} {{ $item->unit_symbol }}</td><td>{{ $rp($item->unit_price) }}</td><td>{{ $rp($item->line_total) }}</td></tr>
@endforeach
<tr><td colspan="3" style="text-align:right">Subtotal</td><td>{{ $rp($quotation->subtotal) }}</td></tr>
@if((float) $quotation->discount_total > 0)<tr><td colspan="3" style="text-align:right">Diskon</td><td>- {{ $rp($quotation->discount_total) }}</td></tr>@endif
<tr><td colspan="3" style="text-align:right"><b>Total</b></td><td><b>{{ $rp($quotation->grand_total) }}</b></td></tr>
</tbody></table></div></div>
@if($transitions)
<div class="card form-card" style="margin-top:12px"><h2>Tahap penawaran</h2>
<form method="post" action="{{ route('quotations.transition', $quotation->id) }}" class="form-grid" style="grid-template-columns:1fr 2fr auto;align-items:end">@csrf
<label>Ubah status menjadi<select name="status">@foreach($transitions as $next)<option value="{{ $next }}">{{ $labels[$next] }}</option>@endforeach</select></label>
<label>Alasan <span class="optional">wajib untuk ditolak / dibatalkan</span><input name="reason" maxlength="255"></label><button class="btn btn-secondary">Simpan</button></form></div>
@endif
@if(in_array($quotation->status, ['draft', 'sent', 'accepted'], true))
<div class="card form-card" style="margin-top:12px"><h2>Masa berlaku</h2><form method="post" action="{{ route('quotations.extend', $quotation->id) }}" class="form-grid" style="grid-template-columns:1fr auto;align-items:end">@csrf
<label>Berlaku sampai<input type="date" name="valid_until" required value="{{ $quotation->valid_until }}"></label><button class="btn btn-secondary">Perpanjang</button></form></div>
@endif
@if($canConvert)
<div class="card form-card" style="margin-top:12px"><h2>Jadikan penjualan</h2>
<p class="muted">Membuat penjualan kredit (piutang) dengan harga sesuai penawaran dan memotong stok. Butuh shift kasir yang terbuka. Promo aktif, poin loyalitas, dan PPN tetap dihitung, jadi total akhir bisa berbeda.</p>
<form method="post" action="{{ route('quotations.convert', $quotation->id) }}" onsubmit="return confirm('Jadikan penawaran ini penjualan kredit? Stok akan terpotong.')" class="form-grid" style="grid-template-columns:2fr auto;align-items:end">@csrf
@if($customers->isNotEmpty())<label>Pelanggan (wajib untuk penjualan kredit)<select name="customer_id" required><option value="">Pilih pelanggan</option>@foreach($customers as $customer)<option value="{{ $customer->id }}">{{ $customer->name }}</option>@endforeach</select></label>@else<div></div>@endif
<button class="btn btn-primary">Jadikan penjualan</button></form></div>
@endif
@endsection
