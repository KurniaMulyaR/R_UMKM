@extends('layouts.app')
@section('title', 'Tambah menu & SOP')
@section('crumb', 'Menu & resep')
@section('content')
@php
    $rows = old('lines') ? collect(old('lines'))->values() : collect([['ingredient_variant_id' => '', 'quantity' => '', 'waste_percent' => 0]]);
@endphp
<div class="page-heading">
    <div><div class="eyebrow">DAPUR & PRODUKSI</div><h1>Tambah menu & SOP resep</h1><p>Menu akan langsung tersedia di kasir. Resepnya memotong stok bahan saat transaksi selesai.</p></div>
    <a class="btn btn-secondary" href="{{ route('recipes.index') }}">Kembali</a>
</div>
@if($errors->any())<div class="alert alert-error">Periksa kembali isian menu dan resep.</div>@endif
@if($ingredients->isEmpty())
    <div class="alert alert-error">Belum ada bahan yang melacak stok. Tambahkan bahan baku di <a href="{{ route('products.index') }}">Produk & stok</a> terlebih dahulu.</div>
@endif
<form method="post" action="{{ route('recipes.store') }}" class="card form-card">
    @csrf
    <h2>Identitas menu</h2>
    <div class="form-grid">
        <label>Judul menu<input name="name" value="{{ old('name') }}" required maxlength="160" placeholder="Contoh: Telor dadar kambing guling"></label>
        <label>Kategori<select name="category_id"><option value="">Tanpa kategori</option>@foreach($categories as $category)<option value="{{ $category->id }}" @selected(old('category_id') === $category->id)>{{ $category->name }}</option>@endforeach</select><span class="optional">Kategori dikelola di Produk & stok.</span></label>
        <label>Satuan jual<select name="unit_id" required>@foreach($units as $unit)<option value="{{ $unit->id }}" @selected(old('unit_id') === $unit->id)>{{ $unit->name }} ({{ $unit->symbol }})</option>@endforeach</select></label>
        <label>Harga jual<input type="number" name="price" min="0" step="1" value="{{ old('price') }}" required placeholder="0"></label>
        <label>SKU <span class="optional">kosongkan untuk dibuat otomatis</span><input name="sku" maxlength="80" value="{{ old('sku') }}" placeholder="MENU-otomatis"></label>
        <label>Hasil resep (porsi)<input type="number" name="yield_quantity" min="0.0001" step="any" value="{{ old('yield_quantity', 1) }}" required></label>
    </div>

    <label class="check-row" style="margin-top:16px"><input type="hidden" name="show_in_product_stock" value="0"><input type="checkbox" name="show_in_product_stock" value="1" @checked(old('show_in_product_stock'))> Tampilkan juga di Produk & stok</label>
    <p class="optional">Pilihan ini hanya mengatur daftar pengelolaan produk. Menu tetap tersedia di kasir dan stok bahan tetap dihitung dari resep.</p>

    <h2 style="margin-top:24px">Bahan resep</h2>
    <div id="recipe-lines">
        @foreach($rows as $i => $row)
            <div class="form-grid recipe-line" style="grid-template-columns:2fr 1fr 1fr auto;align-items:end">
                <label>Bahan baku<select name="lines[{{ $i }}][ingredient_variant_id]" required><option value="">Pilih bahan dari stok</option>@foreach($ingredients as $ingredient)<option value="{{ $ingredient->id }}" @selected(($row['ingredient_variant_id'] ?? '') === $ingredient->id)>{{ $ingredient->product_name }}{{ $ingredient->variant_name !== 'Default' ? ' - '.$ingredient->variant_name : '' }} ({{ $ingredient->symbol }})</option>@endforeach</select></label>
                <label>Jumlah<input type="number" name="lines[{{ $i }}][quantity]" min="0.0001" step="any" value="{{ $row['quantity'] ?? '' }}" required></label>
                <label>Susut %<input type="number" name="lines[{{ $i }}][waste_percent]" min="0" max="90" step="any" value="{{ $row['waste_percent'] ?? 0 }}"></label>
                <button type="button" class="btn btn-secondary" onclick="this.closest('.recipe-line').remove()">Hapus</button>
            </div>
        @endforeach
    </div>
    @error('lines')<div class="alert alert-error">{{ $message }}</div>@enderror
    <div class="form-actions"><button type="button" class="btn btn-secondary" id="add-line">＋ Tambah bahan</button></div>

    <label style="display:block;margin-top:20px">Cara membuat / SOP dapur<textarea name="preparation_steps" rows="6" maxlength="10000" placeholder="1. Siapkan bahan...&#10;2. Masak hingga...&#10;3. Sajikan dengan...">{{ old('preparation_steps') }}</textarea></label>
    <label style="display:block;margin-top:12px">Catatan resep <span class="optional">opsional</span><textarea name="notes" rows="2" maxlength="2000">{{ old('notes') }}</textarea></label>
    @error('preparation_steps')<div class="alert alert-error">{{ $message }}</div>@enderror

    <div class="form-actions"><a class="btn btn-secondary" href="{{ route('recipes.index') }}">Batal</a><button class="btn btn-primary">Simpan menu & SOP</button></div>
</form>
<script>
document.getElementById('add-line').addEventListener('click', function () {
    var box = document.getElementById('recipe-lines');
    var line = box.querySelector('.recipe-line').cloneNode(true);
    var index = Date.now();
    line.querySelectorAll('select,input').forEach(function (el) {
        el.name = el.name.replace(/lines\[[^\]]+\]/, 'lines[' + index + ']');
        el.value = el.name.indexOf('waste') > -1 ? 0 : '';
    });
    box.appendChild(line);
});
</script>
@endsection
