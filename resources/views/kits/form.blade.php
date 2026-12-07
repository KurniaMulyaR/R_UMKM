@extends('layouts.app')
@section('title', $kit ? 'Ubah paket' : 'Paket baru')
@section('crumb','Paket / kit')
@section('content')
@php
    $rows = old('lines') ? collect(old('lines'))->values() : ($lines->isNotEmpty() ? $lines->map(fn ($line) => ['component_variant_id' => $line->variant_id, 'quantity' => $line->quantity])->values() : collect([['component_variant_id' => '', 'quantity' => 1]]));
@endphp
<div class="page-heading"><div><div class="eyebrow">DATA USAHA</div><h1>{{ $kit ? $kit->name : 'Paket baru' }}</h1>
@if($kit)<p>Bisa dirakit sekarang: {{ $available }} paket. Modal komponen Rp {{ number_format($cost, 0, ',', '.') }}.</p>@endif</div><a class="btn btn-secondary" href="{{ route('kits.index') }}">Kembali</a></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
@if($components->isEmpty())<div class="alert alert-error">Belum ada produk berstok untuk dijadikan komponen. Tambahkan dulu di <a href="{{ route('products.index') }}">Produk & persediaan</a>.</div>@endif
<form method="post" action="{{ $kit ? route('kits.update', $kit->id) : route('kits.store') }}" class="card form-card">@csrf @if($kit) @method('PUT') @endif
<div class="form-grid">
<label>Nama paket<input name="name" required maxlength="160" value="{{ old('name', $kit->name ?? '') }}"></label>
<label>Harga jual<input type="number" name="price" min="0" step="1" required value="{{ old('price', $price) }}"></label>
@unless($kit)
<label>SKU <span class="optional">kosongkan untuk dibuat otomatis</span><input name="sku" maxlength="80" value="{{ old('sku') }}"></label>
<label>Kategori<select name="category_id"><option value="">Tanpa kategori</option>@foreach($categories as $category)<option value="{{ $category->id }}" @selected(old('category_id') === $category->id)>{{ $category->name }}</option>@endforeach</select></label>
<label>Satuan jual<select name="unit_id" required>@foreach($units as $unit)<option value="{{ $unit->id }}" @selected(old('unit_id') === $unit->id)>{{ $unit->name }} ({{ $unit->symbol }})</option>@endforeach</select></label>
@endunless
</div>
<h2 style="margin-top:24px">Isi paket</h2>
<div id="kit-lines">
@foreach($rows as $i => $row)
<div class="form-grid kit-line" style="grid-template-columns:2fr 1fr auto;align-items:end">
<label>Produk<select name="lines[{{ $i }}][component_variant_id]" required><option value="">Pilih produk stok</option>@foreach($components as $component)<option value="{{ $component->id }}" @selected(($row['component_variant_id'] ?? '') === $component->id)>{{ $component->name }} ({{ $component->symbol }})</option>@endforeach</select></label>
<label>Jumlah per paket<input type="number" name="lines[{{ $i }}][quantity]" min="0.0001" step="any" required value="{{ $row['quantity'] ?? 1 }}"></label>
<button type="button" class="btn btn-secondary" onclick="this.closest('.kit-line').remove()">Hapus</button></div>
@endforeach
</div>
<template id="kit-line-template"><div class="form-grid kit-line" style="grid-template-columns:2fr 1fr auto;align-items:end">
<label>Produk<select name="lines[__I__][component_variant_id]" required><option value="">Pilih produk stok</option>@foreach($components as $component)<option value="{{ $component->id }}">{{ $component->name }} ({{ $component->symbol }})</option>@endforeach</select></label>
<label>Jumlah per paket<input type="number" name="lines[__I__][quantity]" min="0.0001" step="any" required value="1"></label>
<button type="button" class="btn btn-secondary" onclick="this.closest('.kit-line').remove()">Hapus</button></div></template>
<p><button type="button" class="btn btn-secondary" onclick="var n=Date.now();document.getElementById('kit-lines').insertAdjacentHTML('beforeend',document.getElementById('kit-line-template').innerHTML.replaceAll('__I__',n))">Tambah komponen</button></p>
<div class="form-actions"><button class="btn btn-primary">Simpan paket</button></div></form>
@if($kit)<form method="post" action="{{ route('kits.destroy', $kit->id) }}" style="margin-top:12px" onsubmit="return confirm('Nonaktifkan paket ini?')">@csrf @method('DELETE')<button class="btn btn-secondary">Nonaktifkan paket</button></form>@endif
@endsection
