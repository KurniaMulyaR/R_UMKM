@extends('layouts.app')
@section('title','Edit produk')
@section('crumb')<a href="{{ route('products.index') }}">Produk & stok</a> <span>/</span> Edit produk@endsection
@section('content')
<div class="page-heading"><div><div class="eyebrow">KATALOG USAHA</div><h1>Edit produk</h1><p>Perubahan harga berlaku untuk transaksi berikutnya. Riwayat lama tetap tersimpan.</p></div><div><a class="btn btn-secondary" href="{{ route('products.variants', $product->id) }}">Varian &amp; satuan</a> <a class="btn btn-secondary" href="{{ route('products.index') }}">← Kembali</a></div></div>
<div class="card form-card"><form method="post" action="{{ route('products.update',$product->id) }}">@csrf @method('PUT')<div class="form-grid"><label>Nama produk<input name="name" value="{{ old('name',$product->name) }}" required maxlength="160"></label><label>SKU<input name="sku" value="{{ old('sku',$product->sku) }}" required maxlength="80"></label><label>Kategori<select id="edit-product-category" name="category_id"><option value="">Tanpa kategori</option>@foreach($categories as $category)<option value="{{ $category->id }}" @selected(old('category_id',$product->category_id)===$category->id)>{{ $category->name }}</option>@endforeach</select></label><label>Satuan<select name="unit_id" required>@foreach($units as $unit)<option value="{{ $unit->id }}" @selected(old('unit_id',$product->base_unit_id)===$unit->id)>{{ $unit->name }} ({{ $unit->symbol }})</option>@endforeach</select></label><label>Harga jual<input name="price" type="number" min="0" step="1" value="{{ old('price',$price->price ?? 0) }}" required></label><label>Modal per satuan<input name="cost_price" type="number" min="0" step="1" value="{{ old('cost_price',$variant->cost_price ?? 0) }}"></label><label>Peringatan stok minimum<input name="min_stock" type="number" min="0" step="0.0001" value="{{ old('min_stock',$product->min_stock ?? 0) }}"></label><label>Pemasok utama <span class="optional">dipakai di rekomendasi restock</span><select name="primary_supplier_id"><option value="">Belum ditentukan</option>@foreach($suppliers as $supplier)<option value="{{ $supplier->id }}" @selected(old('primary_supplier_id',$product->primary_supplier_id)===$supplier->id)>{{ $supplier->name }}</option>@endforeach</select></label><label>Isi per kemasan beli <span class="optional">pesanan dibulatkan ke kelipatan ini, mis. 12 per dus</span><input name="purchase_pack_size" type="number" min="0.0001" step="0.0001" value="{{ old('purchase_pack_size',(float) ($product->purchase_pack_size ?? 1)) }}"></label><label>Barcode<input name="barcode" maxlength="128" value="{{ old('barcode',$barcode) }}" placeholder="Scan atau ketik barcode"></label>@if($product->product_type === 'menu')<div class="notice" style="grid-column:1/-1">Menu ini stoknya dihitung dari bahan resep. Kelola komposisi dan SOP di <a href="{{ route('recipes.edit', $variant->id) }}">Menu &amp; Resep</a>.</div>@else<label class="check-row"><input type="hidden" name="track_stock" value="0"><input type="checkbox" name="track_stock" value="1" @checked(old('track_stock',$product->track_stock))> Pantau stok produk ini</label><label class="check-row"><input type="hidden" name="track_batch" value="0"><input id="edit-product-track-batch" type="checkbox" name="track_batch" value="1" @checked(old('track_batch',$product->track_batch))> Lacak batch &amp; tanggal kedaluwarsa</label><p class="optional" style="grid-column:1/-1">Kategori makanan/minuman otomatis dilacak dan wajib diisi tanggal kedaluwarsanya saat barang diterima.</p>@endif</div><div class="form-actions"><a class="btn btn-secondary" href="{{ route('products.index') }}">Batal</a><button class="btn btn-primary">Simpan perubahan</button></div></form></div>
@if(($supplierPrices ?? collect())->isNotEmpty())
<div class="card form-card" style="margin-top:16px"><h2>Foto produk</h2>
    @if($product->image_path)<img src="{{ route('products.photo.show', $product->id) }}" alt="Foto {{ $product->name }}" style="max-width:160px;border-radius:10px;display:block;margin-bottom:8px">
        <form method="post" action="{{ route('products.photo.destroy', $product->id) }}" onsubmit="return confirm('Hapus foto?')" style="margin-bottom:8px">@csrf @method('DELETE')<button class="btn btn-secondary">Hapus foto</button></form>@endif
    <form method="post" action="{{ route('products.photo', $product->id) }}" enctype="multipart/form-data">@csrf
        <label>{{ $product->image_path ? 'Ganti foto' : 'Unggah foto' }}<input type="file" name="photo" accept="image/*" required></label>
        <p class="optional">JPG, PNG, atau WebP maksimal 4 MB. Tampil di katalog dan halaman produk toko online, dan menjadi gambar saat tautan produk dibagikan.</p>
        <div class="form-actions"><button class="btn btn-primary">Simpan foto</button></div></form></div>

<div class="card section-card"><div class="section-title"><h2>Harga beli per pemasok</h2></div>
    <div class="table-wrap"><table><thead><tr><th>PEMASOK</th><th class="text-right">HARGA TERAKHIR</th><th class="text-right">TERENDAH</th><th>TERAKHIR BELI</th><th class="text-right">JUMLAH PESANAN</th></tr></thead><tbody>
    @foreach($supplierPrices as $row)<tr><td>{{ $row->supplier_name }}@if($loop->first && $supplierPrices->count() > 1) <span class="status">termurah</span>@endif</td><td class="money text-right">Rp {{ number_format($row->last_cost,0,',','.') }}</td><td class="money text-right">Rp {{ number_format($row->lowest_cost,0,',','.') }}</td><td>{{ \Illuminate\Support\Carbon::parse($row->last_at)->format('d M Y') }}</td><td class="text-right">{{ $row->order_count }}</td></tr>@endforeach
    </tbody></table></div><p class="muted">Dari pesanan beli yang sudah disetujui. Draf dan pesanan batal tidak dihitung.</p></div>
@endif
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
