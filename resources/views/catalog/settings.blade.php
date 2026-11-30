@extends('layouts.app')
@section('title','Toko online')
@section('crumb','Toko online')
@section('content')
<div class="page-heading"><div><div class="eyebrow">DATA USAHA</div><h1>Toko online</h1><p>Halaman publik dan katalog produk. Pengunjung memesan lewat WhatsApp. Harga modal dan jumlah stok tidak pernah ditampilkan.</p></div>
    @if($settings['enabled'])<a class="btn btn-secondary" href="{{ $publicUrl }}" target="_blank" rel="noopener">Buka halaman toko</a>@endif</div>
<div class="card form-card" style="margin-bottom:20px"><h2>Halaman toko</h2>
    <form method="post" action="{{ route('catalog.settings.update') }}">@csrf @method('PUT')
        <label style="flex-direction:row;gap:8px;align-items:center"><input type="checkbox" name="catalog_enabled" value="1" @checked(old('catalog_enabled', $settings['enabled']))> Aktifkan halaman toko publik</label>
        <div class="form-grid">
            <label>Alamat halaman<input name="slug" required maxlength="40" value="{{ old('slug', $tenant->slug) }}"></label>
            <label>Nomor WhatsApp pesanan<input name="catalog_whatsapp" value="{{ old('catalog_whatsapp', $settings['whatsapp']) }}" placeholder="08123456789"></label>
            <label>Slogan <span class="optional">opsional</span><input name="catalog_tagline" maxlength="160" value="{{ old('catalog_tagline', $settings['tagline']) }}"></label>
            <label>Jam buka <span class="optional">opsional</span><input name="catalog_hours" maxlength="200" value="{{ old('catalog_hours', $settings['hours']) }}"></label>
            <label>Alamat toko <span class="optional">opsional</span><input name="catalog_address" maxlength="300" value="{{ old('catalog_address', $settings['address']) }}"></label>
        </div>
        <label>Tentang usaha <span class="optional">opsional</span><textarea name="catalog_about" rows="3" maxlength="800">{{ old('catalog_about', $settings['about']) }}</textarea></label>
        <p class="optional">Alamat halaman: {{ url('/toko') }}/<b>{{ old('slug', $tenant->slug) }}</b>. Gunakan huruf kecil, angka, dan tanda hubung.</p>
        <div class="form-actions"><button class="btn btn-primary">Simpan</button></div>
    </form></div>
<div class="card form-card"><h2>Produk yang ditampilkan</h2>
    <form method="post" action="{{ route('catalog.settings.products') }}">@csrf
        <p><button class="btn btn-secondary" type="button" onclick="document.querySelectorAll('.catalog-check').forEach(function(c){c.checked=true})">Pilih semua</button>
            <button class="btn btn-secondary" type="button" onclick="document.querySelectorAll('.catalog-check').forEach(function(c){c.checked=false})">Kosongkan</button></p>
        <div class="table-wrap"><table><thead><tr><th>TAMPILKAN</th><th>PRODUK</th><th>KATEGORI</th></tr></thead><tbody>
            @forelse($products as $p)<tr><td><input class="catalog-check" type="checkbox" name="visible[]" value="{{ $p->id }}" @checked($p->show_in_catalog)></td><td>{{ $p->name }}</td><td>{{ $p->category_name ?: '-' }}</td></tr>
            @empty<tr><td colspan="3">Belum ada produk.</td></tr>@endforelse
        </tbody></table></div>
        <p class="optional">Produk hanya muncul bila punya harga jual aktif. Ketersediaan (Tersedia/Habis) mengikuti stok semua outlet.</p>
        <div class="form-actions"><button class="btn btn-primary">Simpan pilihan produk</button></div>
    </form></div>
@endsection
