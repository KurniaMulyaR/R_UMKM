@extends('layouts.app')
@section('title','Pengajuan cicilan')
@section('crumb','Cicilan syariah')
@section('content')
<div class="page-heading"><div><div class="eyebrow">CICILAN SYARIAH</div><h1>Pengajuan cicilan</h1><p>Pengajuan harus disetujui dulu sebelum barang diserahkan. Margin dan jadwal dikunci sejak pengajuan dibuat.</p></div><a class="btn btn-secondary" href="{{ route('installments.index') }}">Kembali</a></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<form method="post" action="{{ route('installments.store') }}" class="card form-card">@csrf
<div class="form-grid">
<label>Pelanggan<select name="customer_id" required><option value="">Pilih pelanggan</option>@foreach($customers as $customer)<option value="{{ $customer->id }}" @selected(old('customer_id') === $customer->id)>{{ $customer->name }}</option>@endforeach</select></label>
<label>Pekerjaan<input name="occupation" maxlength="160" value="{{ old('occupation') }}"></label>
<label>Penghasilan <span class="optional">keterangan</span><input name="income_note" maxlength="160" value="{{ old('income_note') }}"></label>
<label>Penjamin / jaminan <span class="optional">bila diminta toko</span><input name="guarantor" maxlength="255" value="{{ old('guarantor') }}"></label>
</div>
<h2 style="margin-top:24px">Barang</h2>
@php $rows = old('lines') ?: [['variant_id' => '', 'quantity' => 1, 'unit_price' => '']]; @endphp
<div id="c-lines">@foreach($rows as $i => $row)
<div class="form-grid c-line" style="grid-template-columns:2fr 1fr 1fr auto;align-items:end">
<label>Produk<select name="lines[{{ $i }}][variant_id]" required onchange="cPrice(this)"><option value="">Pilih produk</option>@foreach($catalog as $item)<option value="{{ $item->id }}" data-price="{{ $item->price + 0 }}" @selected(($row['variant_id'] ?? '') === $item->id)>{{ $item->label }}</option>@endforeach</select></label>
<label>Jumlah<input type="number" name="lines[{{ $i }}][quantity]" min="0.0001" step="any" required value="{{ $row['quantity'] ?? 1 }}"></label>
<label>Harga tunai satuan<input type="number" name="lines[{{ $i }}][unit_price]" min="0" step="any" required value="{{ $row['unit_price'] ?? '' }}"></label>
<button type="button" class="btn btn-secondary" onclick="this.closest('.c-line').remove()">Hapus</button></div>@endforeach</div>
<template id="c-template"><div class="form-grid c-line" style="grid-template-columns:2fr 1fr 1fr auto;align-items:end">
<label>Produk<select name="lines[__I__][variant_id]" required onchange="cPrice(this)"><option value="">Pilih produk</option>@foreach($catalog as $item)<option value="{{ $item->id }}" data-price="{{ $item->price + 0 }}">{{ $item->label }}</option>@endforeach</select></label>
<label>Jumlah<input type="number" name="lines[__I__][quantity]" min="0.0001" step="any" required value="1"></label>
<label>Harga tunai satuan<input type="number" name="lines[__I__][unit_price]" min="0" step="any" required></label>
<button type="button" class="btn btn-secondary" onclick="this.closest('.c-line').remove()">Hapus</button></div></template>
<p><button type="button" class="btn btn-secondary" onclick="var n=Date.now();document.getElementById('c-lines').insertAdjacentHTML('beforeend',document.getElementById('c-template').innerHTML.replaceAll('__I__',n))">Tambah baris</button></p>
<h2 style="margin-top:16px">Skema</h2>
<div class="form-grid">
<label>Uang muka (Rp)<input type="number" name="down_payment" min="0" step="any" value="{{ old('down_payment', 0) }}"></label>
<label>Tenor<select name="tenor_months" required>@foreach($settings['schemes'] as $months => $rate)<option value="{{ $months }}" @selected((int) old('tenor_months') === $months)>{{ $months }} bulan, margin {{ rtrim(rtrim(number_format($rate, 3, ',', '.'), '0'), ',') }}% / tahun</option>@endforeach</select></label>
<label>Jatuh tempo cicilan pertama<input type="date" name="first_due_date" required value="{{ old('first_due_date', $firstDue) }}"></label>
<label>Catatan<textarea name="notes" rows="2" maxlength="2000">{{ old('notes') }}</textarea></label>
</div>
<p class="muted">Uang muka minimum {{ rtrim(rtrim(number_format($settings['min_dp_percent'], 2, ',', '.'), '0'), ',') ?: '0' }}%. Promo, loyalitas, atau PPN yang aktif bisa mengubah total penjualan saat serah barang; matikan dulu bila ingin harga akad tetap.</p>
<div class="form-actions"><button class="btn btn-primary">Simpan pengajuan</button></div></form>
<script>function cPrice(select){var price=select.selectedOptions[0]&&select.selectedOptions[0].dataset.price;var input=select.closest('.c-line').querySelector('input[name$="[unit_price]"]');if(price&&(!input.value||input.value==='0')){input.value=price;}}</script>
@endsection
