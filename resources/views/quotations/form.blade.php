@extends('layouts.app')
@section('title', $quotation ? 'Ubah penawaran' : 'Penawaran baru')
@section('crumb','Penawaran harga')
@section('content')
@php
    $rows = old('lines') ? collect(old('lines'))->values() : ($lines->isNotEmpty() ? $lines->map(fn ($line) => ['variant_id' => $line->product_variant_id, 'quantity' => $line->quantity + 0, 'unit_price' => $line->unit_price + 0])->values() : collect([['variant_id' => '', 'quantity' => 1, 'unit_price' => '']]));
@endphp
<div class="page-heading"><div><div class="eyebrow">PENJUALAN</div><h1>{{ $quotation ? $quotation->quotation_number : 'Penawaran baru' }}</h1></div><a class="btn btn-secondary" href="{{ $quotation ? route('quotations.show', $quotation->id) : route('quotations.index') }}">Kembali</a></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<form method="post" action="{{ $quotation ? route('quotations.update', $quotation->id) : route('quotations.store') }}" class="card form-card">@csrf @if($quotation) @method('PUT') @endif
<div class="form-grid">
<label>Pelanggan terdaftar <span class="optional">opsional</span><select name="customer_id" id="q-customer"><option value="">Pelanggan baru / belum terdaftar</option>@foreach($customers as $customer)<option value="{{ $customer->id }}" @selected(old('customer_id', $quotation->customer_id ?? '') === $customer->id)>{{ $customer->name }}</option>@endforeach</select></label>
<label>Nama (jika belum terdaftar)<input name="customer_name" maxlength="160" value="{{ old('customer_name', $quotation->customer_name ?? '') }}"></label>
<label>Alamat<input name="customer_address" maxlength="500" value="{{ old('customer_address', $quotation->customer_address ?? '') }}"></label>
<label>Telepon<input name="customer_phone" maxlength="40" value="{{ old('customer_phone', $quotation->customer_phone ?? '') }}"></label>
<label>Tanggal penawaran<input type="date" name="quotation_date" required value="{{ old('quotation_date', $quotation->quotation_date ?? $today) }}"></label>
<label>Berlaku sampai<input type="date" name="valid_until" required value="{{ old('valid_until', $quotation->valid_until ?? $validUntilDefault) }}"></label>
</div>
<h2 style="margin-top:24px">Barang / jasa</h2>
<div id="q-lines">
@foreach($rows as $i => $row)
<div class="form-grid q-line" style="grid-template-columns:2fr 1fr 1fr auto;align-items:end">
<label>Produk<select name="lines[{{ $i }}][variant_id]" required onchange="qPrice(this)"><option value="">Pilih produk</option>@foreach($catalog as $item)<option value="{{ $item->id }}" data-price="{{ $item->price + 0 }}" @selected(($row['variant_id'] ?? '') === $item->id)>{{ $item->label }} ({{ $item->symbol }})</option>@endforeach</select></label>
<label>Jumlah<input type="number" name="lines[{{ $i }}][quantity]" min="0.0001" step="any" required value="{{ $row['quantity'] ?? 1 }}"></label>
<label>Harga satuan<input type="number" name="lines[{{ $i }}][unit_price]" min="0" step="any" required value="{{ $row['unit_price'] ?? '' }}"></label>
<button type="button" class="btn btn-secondary" onclick="this.closest('.q-line').remove()">Hapus</button></div>
@endforeach
</div>
<template id="q-line-template"><div class="form-grid q-line" style="grid-template-columns:2fr 1fr 1fr auto;align-items:end">
<label>Produk<select name="lines[__I__][variant_id]" required onchange="qPrice(this)"><option value="">Pilih produk</option>@foreach($catalog as $item)<option value="{{ $item->id }}" data-price="{{ $item->price + 0 }}">{{ $item->label }} ({{ $item->symbol }})</option>@endforeach</select></label>
<label>Jumlah<input type="number" name="lines[__I__][quantity]" min="0.0001" step="any" required value="1"></label>
<label>Harga satuan<input type="number" name="lines[__I__][unit_price]" min="0" step="any" required></label>
<button type="button" class="btn btn-secondary" onclick="this.closest('.q-line').remove()">Hapus</button></div></template>
<p><button type="button" class="btn btn-secondary" onclick="var n=Date.now();document.getElementById('q-lines').insertAdjacentHTML('beforeend',document.getElementById('q-line-template').innerHTML.replaceAll('__I__',n))">Tambah baris</button></p>
<div class="form-grid">
<label>Diskon (Rp)<input type="number" name="discount_total" min="0" step="any" value="{{ old('discount_total', ($quotation->discount_total ?? 0) + 0) }}"></label>
<label>Catatan <span class="optional">tampil di dokumen</span><textarea name="notes" rows="2" maxlength="2000">{{ old('notes', $quotation->notes ?? '') }}</textarea></label>
<label>Syarat & ketentuan<textarea name="terms" rows="2" maxlength="2000">{{ old('terms', $quotation->terms ?? '') }}</textarea></label>
</div>
<div class="form-actions"><button class="btn btn-primary">Simpan penawaran</button></div></form>
<script>function qPrice(select){var price=select.selectedOptions[0]&&select.selectedOptions[0].dataset.price;var input=select.closest('.q-line').querySelector('input[name$="[unit_price]"]');if(price&&(!input.value||input.value==='0')){input.value=price;}}</script>
@endsection
