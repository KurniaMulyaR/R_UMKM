@extends('layouts.app')
@section('title','Buat konten')
@section('crumb')<a href="{{ route('social.index') }}">Media sosial</a> <span>/</span> Buat konten@endsection
@section('content')
<div class="page-heading"><div><div class="eyebrow">MEDIA SOSIAL</div><h1>Buat konten</h1><p>Pilih produk, sistem mengisi caption dari nama, harga, dan stok. Caption bisa kamu ubah sebelum disimpan.</p></div></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<form method="post" action="{{ route('social.store') }}" enctype="multipart/form-data" class="card form-card" id="social-form">@csrf
<div class="form-grid" style="grid-template-columns:repeat(2,1fr)">
<label>Judul internal<input name="title" required maxlength="120" value="{{ old('title') }}" placeholder="Mis. Promo beras akhir tahun"></label>
<label>Produk<select name="product_variant_id" id="f-product"><option value="">Tanpa produk</option>@foreach($products as $product)<option value="{{ $product->id }}" @selected(old('product_variant_id') === $product->id)>{{ $product->name }}@if($product->variant_name && $product->variant_name !== 'Default') ({{ $product->variant_name }})@endif</option>@endforeach</select></label>
<label>Gaya caption<select name="template" id="f-template">@foreach(\App\Support\SocialPlanner::TEMPLATES as $key => $label)<option value="{{ $key }}" @selected(old('template') === $key)>{{ $label }}</option>@endforeach</select></label>
<label>Kode voucher pelacak (opsional)<input name="voucher_code" id="f-voucher" maxlength="40" value="{{ old('voucher_code') }}"></label>
<label>Jadwal posting (opsional)<input type="datetime-local" name="scheduled_at" value="{{ old('scheduled_at') }}"></label>
<label>Gambar (jpg, png, webp, maks 6 MB)<input type="file" name="media" accept="image/jpeg,image/png,image/webp"></label></div>
<fieldset style="margin:12px 0"><legend><b>Platform</b></legend>@foreach(\App\Support\SocialPlanner::PLATFORMS as $key => $platform)<label style="margin-right:14px"><input type="checkbox" name="platforms[]" value="{{ $key }}" @checked(in_array($key, old('platforms', ['instagram', 'facebook'])))> {{ $platform['label'] }}</label>@endforeach</fieldset>
<label>Caption <button type="button" class="btn btn-secondary" id="btn-compose">Isi otomatis dari produk</button><textarea name="caption" id="f-caption" rows="5" maxlength="2200">{{ old('caption') }}</textarea></label>
<label>Hashtag<input name="hashtags" id="f-hashtags" maxlength="400" value="{{ old('hashtags') }}"></label>
<p class="muted">Kosongkan caption dan hashtag untuk diisi otomatis saat disimpan. Platform memotong hashtag dan teks sesuai batasnya masing-masing.</p>
<div class="form-actions"><button class="btn btn-primary">Simpan konten</button></div></form>
<script>document.getElementById('btn-compose').addEventListener('click', function () {
  var body = new URLSearchParams({product_variant_id: document.getElementById('f-product').value, template: document.getElementById('f-template').value, voucher_code: document.getElementById('f-voucher').value});
  fetch(@json(route('social.compose')), {method: 'POST', headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': @json(csrf_token()), 'Content-Type': 'application/x-www-form-urlencoded'}, body: body})
    .then(function (r) { return r.json(); }).then(function (d) { if (d.caption) { document.getElementById('f-caption').value = d.caption; document.getElementById('f-hashtags').value = d.hashtags; } else { alert(Object.values(d.errors || {})[0] || 'Gagal membuat caption.'); } });
});</script>
@endsection
