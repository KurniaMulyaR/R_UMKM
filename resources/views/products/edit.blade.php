@extends('layouts.app')
@section('title','Edit produk')
@section('crumb')<a href="{{ route('products.index') }}">Produk & stok</a> <span>/</span> Edit produk@endsection
@section('content')
<div class="page-heading"><div><div class="eyebrow">KATALOG USAHA</div><h1>Edit produk</h1><p>Perubahan harga berlaku untuk transaksi berikutnya. Riwayat lama tetap tersimpan.</p></div><div><a class="btn btn-secondary" href="{{ route('products.variants', $product->id) }}">Varian &amp; satuan</a> <a class="btn btn-secondary" href="{{ route('products.index') }}">← Kembali</a></div></div>
<div class="card form-card"><form method="post" action="{{ route('products.update',$product->id) }}">@csrf @method('PUT')<div class="form-grid"><label>Nama produk<input name="name" value="{{ old('name',$product->name) }}" required maxlength="160"></label><label>SKU<input name="sku" value="{{ old('sku',$product->sku) }}" required maxlength="80"></label><label>Kategori<select id="edit-product-category" name="category_id"><option value="">Tanpa kategori</option>@foreach($categories as $category)<option value="{{ $category->id }}" @selected(old('category_id',$product->category_id)===$category->id)>{{ $category->name }}</option>@endforeach</select></label><label>Satuan<select name="unit_id" required>@foreach($units as $unit)<option value="{{ $unit->id }}" @selected(old('unit_id',$product->base_unit_id)===$unit->id)>{{ $unit->name }} ({{ $unit->symbol }})</option>@endforeach</select></label><label>Harga jual<input name="price" type="number" min="0" step="1" value="{{ old('price',$price->price ?? 0) }}" required></label><label>Modal per satuan<input name="cost_price" type="number" min="0" step="1" value="{{ old('cost_price',$variant->cost_price ?? 0) }}"></label><label>Peringatan stok minimum<input name="min_stock" type="number" min="0" step="0.0001" value="{{ old('min_stock',$product->min_stock ?? 0) }}"></label><label>Pemasok utama <span class="optional">dipakai di rekomendasi restock</span><select name="primary_supplier_id"><option value="">Belum ditentukan</option>@foreach($suppliers as $supplier)<option value="{{ $supplier->id }}" @selected(old('primary_supplier_id',$product->primary_supplier_id)===$supplier->id)>{{ $supplier->name }}</option>@endforeach</select></label><label>Isi per kemasan beli <span class="optional">pesanan dibulatkan ke kelipatan ini, mis. 12 per dus</span><input name="purchase_pack_size" type="number" min="0.0001" step="0.0001" value="{{ old('purchase_pack_size',(float) ($product->purchase_pack_size ?? 1)) }}"></label><label>Barcode<input name="barcode" maxlength="128" value="{{ old('barcode',$barcode) }}" placeholder="Scan atau ketik barcode"></label>@if($product->product_type === 'menu')<div class="notice" style="grid-column:1/-1">Menu ini stoknya dihitung dari bahan resep. Kelola komposisi dan SOP di <a href="{{ route('recipes.edit', $variant->id) }}">Menu &amp; Resep</a>.</div>@else<label class="check-row"><input type="hidden" name="track_stock" value="0"><input type="checkbox" name="track_stock" value="1" @checked(old('track_stock',$product->track_stock))> Pantau stok produk ini</label><label class="check-row"><input type="hidden" name="track_batch" value="0"><input id="edit-product-track-batch" type="checkbox" name="track_batch" value="1" @checked(old('track_batch',$product->track_batch))> Lacak batch &amp; tanggal kedaluwarsa</label><p class="optional" style="grid-column:1/-1">Kategori makanan/minuman otomatis dilacak dan wajib diisi tanggal kedaluwarsanya saat barang diterima.</p>@endif</div><div class="form-actions"><a class="btn btn-secondary" href="{{ route('products.index') }}">Batal</a><button class="btn btn-primary">Simpan perubahan</button></div></form></div>
@endsection
@push('scripts')
<script>
(() => {
    const category = document.getElementById('edit-product-category');
    const trackBatch = document.getElementById('edit-product-track-batch');
    if (!category || !trackBatch) return;
    const requiresExpiry = (label) => /makanan|minuman|food|beverage|drink/i.test(label || '');
    const applyCategory = () => {
        if (requiresExpiry(category.selectedOptions[0]?.textContent)) trackBatch.checked = true;
    };
    applyCategory();
    category.addEventListener('change', applyCategory);
})();
</script>
@endpush
