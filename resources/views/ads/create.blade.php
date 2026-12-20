@extends('layouts.app')
@section('title','Siapkan iklan')
@section('crumb')<a href="{{ route('ads.index') }}">Iklan Meta</a> <span>/</span> Siapkan iklan@endsection
@section('content')
<div class="page-heading"><div><div class="eyebrow">PROMOSI</div><h1>Siapkan iklan</h1><p>Pilih produk, atur anggaran, lalu tentukan target. Hasilnya berupa materi dan pengaturan yang tinggal disalin ke Ads Manager.</p></div></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<form method="post" action="{{ route('ads.store') }}" class="card form-card" id="ad-form">@csrf
<h2>0. Preset jenis usaha</h2>
<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px">@foreach($presets as $key => $preset)<button type="button" class="btn btn-secondary" data-preset="{{ $key }}" data-objective="{{ $preset['objective'] }}" data-budget="{{ $preset['daily_budget'] }}" data-age-min="{{ $preset['age_min'] }}" data-age-max="{{ $preset['age_max'] }}" data-interests="{{ $preset['interests'] }}" data-area="{{ $preset['radius'] }}">{{ $preset['label'] }}</button>@endforeach</div>
<h2>1. Produk dan tujuan</h2>
<div class="form-grid" style="grid-template-columns:repeat(2,1fr)">
<label>Nama iklan<input name="name" required maxlength="120" value="{{ old('name') }}" placeholder="Mis. Promo Akhir Tahun"></label>
<label>Tujuan<select name="objective" id="f-objective">@foreach(\App\Support\AdPlanner::OBJECTIVES as $key => $label)<option value="{{ $key }}" @selected(old('objective', $presets[$defaultPreset]['objective']) === $key)>{{ $label }}</option>@endforeach</select></label>
<label>Produk yang dipromosikan<select name="product_variant_id"><option value="">Seluruh toko</option>@foreach($products as $product)<option value="{{ $product->id }}" @selected(old('product_variant_id') === $product->id)>{{ $product->name }}@if($product->variant_name && $product->variant_name !== 'Default') ({{ $product->variant_name }})@endif</option>@endforeach</select></label>
<label>Kode voucher pelacak (opsional)<input name="voucher_code" maxlength="40" value="{{ old('voucher_code') }}" placeholder="Voucher yang sudah dibuat di Loyalitas"></label></div>
<h2 style="margin-top:16px">2. Anggaran dan durasi</h2>
<div class="form-grid" style="grid-template-columns:repeat(3,1fr)">
<label>Anggaran per hari (Rp)<input type="number" name="daily_budget" id="f-budget" min="10000" step="1000" required value="{{ old('daily_budget', $presets[$defaultPreset]['daily_budget']) }}"></label>
<label>Mulai<input type="date" name="starts_on" required value="{{ old('starts_on', $today) }}"></label>
<label>Selesai<input type="date" name="ends_on" required value="{{ old('ends_on', $defaultEnd) }}"></label></div>
<h2 style="margin-top:16px">3. Target</h2>
<div class="form-grid" style="grid-template-columns:repeat(2,1fr)">
<label>Area<input name="target_area" id="f-area" maxlength="160" value="{{ old('target_area', $presets[$defaultPreset]['radius']) }}"></label>
<label>Minat<input name="interests" id="f-interests" maxlength="255" value="{{ old('interests', $presets[$defaultPreset]['interests']) }}"></label>
<label>Usia dari<input type="number" name="age_min" id="f-age-min" min="13" max="65" required value="{{ old('age_min', $presets[$defaultPreset]['age_min']) }}"></label>
<label>Usia sampai<input type="number" name="age_max" id="f-age-max" min="13" max="65" required value="{{ old('age_max', $presets[$defaultPreset]['age_max']) }}"></label></div>
<div class="form-actions" style="margin-top:14px"><button class="btn btn-primary">Buat rencana iklan</button></div></form>
<script>document.querySelectorAll('[data-preset]').forEach(function (b) { b.addEventListener('click', function () {
  document.getElementById('f-objective').value = b.dataset.objective; document.getElementById('f-budget').value = b.dataset.budget;
  document.getElementById('f-age-min').value = b.dataset.ageMin; document.getElementById('f-age-max').value = b.dataset.ageMax;
  document.getElementById('f-interests').value = b.dataset.interests; document.getElementById('f-area').value = b.dataset.area; }); });</script>
@endsection
