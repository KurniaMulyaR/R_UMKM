@extends('layouts.app')
@section('title','Loyalitas & voucher')
@section('crumb','Loyalitas & voucher')
@section('content')
<div class="page-heading"><div><div class="eyebrow">DATA USAHA</div><h1>Loyalitas & voucher</h1><p>Beri poin untuk pelanggan yang belanja, naik tier sesuai total belanja, dan buat voucher diskon. Poin dan voucher tampil di kasir setelah pelanggan dipilih.</p></div></div>
<div class="card form-card" style="margin-bottom:20px"><h2>Pengaturan poin & tier</h2>
<form method="post" action="{{ route('loyalty.settings') }}">@csrf @method('PUT')
<div class="form-grid">
<label>Program loyalitas<select name="enabled"><option value="1" @selected($settings['enabled'])>Aktif</option><option value="0" @selected(! $settings['enabled'])>Nonaktif</option></select></label>
<label>1 poin per belanja (Rp)<input name="earn_per" type="number" min="1" step="1" value="{{ (int) $settings['earn_per'] }}" required></label>
<label>Nilai 1 poin saat ditukar (Rp)<input name="redeem_value" type="number" min="1" step="1" value="{{ (int) $settings['redeem_value'] }}" required></label>
<label>Minimal tukar (poin)<input name="min_redeem" type="number" min="1" value="{{ $settings['min_redeem'] }}" required></label>
<label>Maksimal tukar (% belanja)<input name="max_redeem_percent" type="number" min="1" max="100" step="0.01" value="{{ rtrim(rtrim(number_format($settings['max_redeem_percent'], 2, '.', ''), '0'), '.') }}" required></label>
<label>Poin hangus setelah (bulan, 0 = tidak hangus)<input name="expiry_months" type="number" min="0" max="120" value="{{ $settings['expiry_months'] }}" required></label>
</div>
<h3 style="margin:16px 0 8px">Tier pelanggan</h3>
<div class="form-grid">
@for($i = 0; $i < 4; $i++)
    @php($tier = $settings['tiers'][$i] ?? ['name' => '', 'min_spend' => '', 'multiplier' => ''])
    <label>Tier {{ $i + 1 }} · nama<input name="tiers[{{ $i }}][name]" maxlength="40" value="{{ $tier['name'] }}"></label>
    <label>Total belanja mulai (Rp)<input name="tiers[{{ $i }}][min_spend]" type="number" min="0" value="{{ $tier['min_spend'] !== '' ? (int) $tier['min_spend'] : '' }}"></label>
    <label>Pengali poin<input name="tiers[{{ $i }}][multiplier]" type="number" min="0" max="10" step="0.05" value="{{ $tier['multiplier'] }}"></label>
@endfor
</div>
<p class="muted" style="margin-top:8px">Tier pertama harus mulai dari Rp 0. Pengali 1,5 berarti poin yang didapat 1,5 kali lipat. Poin dan voucher dicatat sebagai diskon penjualan, bukan kewajiban terpisah. Poin beredar saat ini: {{ number_format($outstandingPoints, 0, ',', '.') }}.</p>
@error('tiers')<p class="field-error">{{ $message }}</p>@enderror
<div class="form-actions"><button class="btn btn-primary">Simpan pengaturan</button></div></form></div>

<div class="card form-card" style="margin-bottom:20px"><h2>Voucher baru</h2>
<form method="post" action="{{ route('loyalty.vouchers.store') }}">@csrf
<div class="form-grid">
<label>Kode<input name="code" maxlength="40" required placeholder="HEMAT10" value="{{ old('code') }}"></label>
<label>Nama voucher<input name="name" maxlength="160" required value="{{ old('name') }}"></label>
<label>Jenis<select name="discount_kind"><option value="fixed">Nominal (Rp)</option><option value="percent">Persen (%)</option></select></label>
<label>Nilai<input name="discount_value" type="number" min="1" step="0.01" required value="{{ old('discount_value') }}"></label>
<label>Minimal belanja (Rp)<input name="min_purchase" type="number" min="0" value="{{ old('min_purchase', 0) }}"></label>
<label>Batas diskon persen (Rp)<input name="max_discount" type="number" min="1" value="{{ old('max_discount') }}"></label>
<label>Kuota pemakaian<input name="usage_limit" type="number" min="1" placeholder="Tanpa batas" value="{{ old('usage_limit') }}"></label>
<label>Mulai<input name="starts_on" type="date" value="{{ old('starts_on') }}"></label>
<label>Berakhir<input name="ends_on" type="date" value="{{ old('ends_on') }}"></label>
<label class="check-row"><input type="checkbox" name="once_per_customer" value="1"> Satu kali per pelanggan</label>
</div>
@if($errors->any() && ! $errors->has('tiers'))<p class="field-error">{{ $errors->first() }}</p>@endif
<div class="form-actions"><button class="btn btn-primary">Buat voucher</button></div></form></div>

<div class="card section-card" style="margin-bottom:20px"><div class="table-wrap"><table>
<thead><tr><th>VOUCHER</th><th>DISKON</th><th>SYARAT</th><th>PEMAKAIAN</th><th>STATUS</th><th></th></tr></thead><tbody>
@forelse($vouchers as $voucher)
<tr><td><b class="td-main">{{ $voucher->code }}</b><span class="td-sub">{{ $voucher->name }}</span></td>
<td>{{ $voucher->discount_kind === 'percent' ? rtrim(rtrim(number_format($voucher->discount_value, 2, '.', ''), '0'), '.').'%'.($voucher->max_discount ? ' (maks Rp '.number_format($voucher->max_discount, 0, ',', '.').')' : '') : 'Rp '.number_format($voucher->discount_value, 0, ',', '.') }}</td>
<td>{{ $voucher->min_purchase > 0 ? 'Min Rp '.number_format($voucher->min_purchase, 0, ',', '.') : 'Tanpa minimal' }}{{ $voucher->once_per_customer ? ' · 1x per pelanggan' : '' }}<span class="td-sub">{{ $voucher->starts_on || $voucher->ends_on ? ($voucher->starts_on ?: 'Sekarang').' – '.($voucher->ends_on ?: 'Tanpa batas') : 'Tanpa batas waktu' }}</span></td>
<td>{{ $voucher->used_count }}{{ $voucher->usage_limit ? ' / '.$voucher->usage_limit : '' }}</td>
<td><span class="status {{ $voucher->state === 'Berlaku' ? '' : 'voided' }}">{{ $voucher->state }}</span></td>
<td><form method="post" action="{{ route('loyalty.vouchers.toggle', $voucher->id) }}">@csrf<button class="btn btn-secondary">{{ $voucher->is_active ? 'Nonaktifkan' : 'Aktifkan' }}</button></form></td></tr>
@empty
<tr><td colspan="6"><div class="empty-state"><div class="empty-icon">%</div><b>Belum ada voucher</b><span>Buat voucher pertama di atas.</span></div></td></tr>
@endforelse
</tbody></table></div></div>

<div class="card section-card"><h2 style="padding:16px 16px 0">Pelanggan teratas</h2><div class="table-wrap"><table>
<thead><tr><th>PELANGGAN</th><th>TOTAL BELANJA</th><th>POIN</th></tr></thead><tbody>
@forelse($topCustomers as $customer)
<tr><td><a class="td-main" href="{{ route('loyalty.customer', $customer->id) }}">{{ $customer->name }}</a></td><td>Rp {{ number_format($customer->loyalty_spend, 0, ',', '.') }}</td><td>{{ number_format($customer->loyalty_points, 0, ',', '.') }}</td></tr>
@empty
<tr><td colspan="3"><div class="empty-state"><b>Belum ada data</b><span>Pelanggan muncul setelah belanja dengan program aktif.</span></div></td></tr>
@endforelse
</tbody></table></div></div>
@endsection
