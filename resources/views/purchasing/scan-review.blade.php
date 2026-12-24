@extends('layouts.app')
@section('title','Periksa nota pembelian')
@section('crumb','Pesanan beli')
@section('content')
<div class="page-heading"><div><div class="eyebrow">NOTA PEMBELIAN</div><h1>Periksa nota</h1><p>Hasil bacaan AI hanya draf. Periksa pemasok, produk, jumlah, dan harga; belum ada yang tersimpan.</p></div><a class="btn btn-secondary" href="{{ route('purchasing.index') }}">← Batal</a></div>
@foreach($scan['warnings'] as $warning)<div class="alert">{{ $warning }}</div>@endforeach
<form method="post" action="{{ route('purchasing.scan.create') }}" class="card section-card">@csrf
    <div class="form-grid">
        <label>Pemasok<select name="supplier_id" required><option value="">Pilih pemasok</option>@foreach($suppliers as $supplier)<option value="{{ $supplier->id }}" @selected(old('supplier_id', $scan['supplier_id']) === $supplier->id)>{{ $supplier->name }}</option>@endforeach</select>@if($scan['supplier_name'] !== '')<small class="muted">Di nota: {{ $scan['supplier_name'] }}</small>@endif</label>
        <label>Nomor nota pemasok<input name="supplier_invoice_number" maxlength="80" value="{{ old('supplier_invoice_number', $scan['invoice_number']) }}"></label>
        <label>Tanggal nota<input type="date" name="supplier_invoice_date" value="{{ old('supplier_invoice_date', $scan['invoice_date']) }}"></label>
    </div>
    <div class="table-wrap"><table>
        <thead><tr><th>PAKAI</th><th>TERTULIS DI NOTA</th><th>PRODUK</th><th class="text-right">JUMLAH</th><th class="text-right">HARGA SATUAN</th><th>KEDALUWARSA (bila ada)</th></tr></thead>
        <tbody>
        @foreach($scan['lines'] as $i => $line)
            @php $variantId = old("items.$i.variant_id", $line['variant_id']); @endphp
            <tr>
                <td><input type="checkbox" name="items[{{ $i }}][include]" value="1" @checked(old('items') ? old("items.$i.include") : $line['variant_id'] !== null)></td>
                <td>{{ $line['name'] }}@if($line['unit']) <small class="muted">({{ $line['unit'] }})</small>@endif<input type="hidden" name="items[{{ $i }}][name]" value="{{ $line['name'] }}">@if($line['note'])<br><small class="muted">{{ $line['note'] }}</small>@endif</td>
                <td><select name="items[{{ $i }}][variant_id]"><option value="">— Pilih produk —</option><option value="{{ $newProduct }}" @selected($variantId === $newProduct)>＋ Buat produk baru</option><option value="__asset__" @selected($variantId === '__asset__')>Catat sebagai aset (bukan stok)</option>
                    @foreach($line['candidates'] as $candidate)<option value="{{ $candidate['id'] }}" @selected($variantId === $candidate['id'])>{{ $candidate['label'] }} ({{ round($candidate['score'] * 100) }}%)</option>@endforeach
                    <optgroup label="Semua produk">@foreach($catalog as $product)<option value="{{ $product['id'] }}" @selected($variantId === $product['id'])>{{ $product['label'] }}</option>@endforeach</optgroup></select>
                    <div style="margin-top:6px;font-size:12px"><small class="muted">Bila "Catat sebagai aset":</small>
                        <select name="items[{{ $i }}][asset_category]">@foreach(\App\Http\Controllers\AssetController::CATEGORIES as $key => $label)<option value="{{ $key }}" @selected(old("items.$i.asset_category") === $key)>{{ $label }}</option>@endforeach</select>
                        <input type="number" name="items[{{ $i }}][useful_life_months]" min="1" max="600" value="{{ old("items.$i.useful_life_months", 60) }}" title="Umur pakai (bulan)" style="width:90px">
                        <br><small class="muted">Bila "Buat produk baru":</small>
                        <input name="items[{{ $i }}][new_name]" value="{{ old("items.$i.new_name", $line['name']) }}" maxlength="160" placeholder="Nama produk" style="width:100%">
                        <select name="items[{{ $i }}][new_unit_id]">@foreach($units as $unit)<option value="{{ $unit->id }}" @selected(old("items.$i.new_unit_id", $line['new_unit_id']) === $unit->id)>{{ $unit->name }} ({{ $unit->symbol }})</option>@endforeach</select>
                        <input type="number" step="any" min="0" name="items[{{ $i }}][new_price]" value="{{ old("items.$i.new_price", $line['new_price']) }}" placeholder="Harga jual" style="width:110px">
                        <select name="items[{{ $i }}][new_category_id]"><option value="">Tanpa kategori</option>@foreach($categories as $category)<option value="{{ $category->id }}" @selected(old("items.$i.new_category_id") === $category->id)>{{ $category->name }}</option>@endforeach</select>
                        <input name="items[{{ $i }}][new_sku]" value="{{ old("items.$i.new_sku") }}" maxlength="80" placeholder="SKU (kosong = otomatis)" style="width:150px">
                        <input name="items[{{ $i }}][new_barcode]" value="{{ old("items.$i.new_barcode") }}" maxlength="128" placeholder="Barcode (opsional)" style="width:150px"></div></td>
                <td class="text-right"><input type="number" step="any" min="0" name="items[{{ $i }}][quantity]" value="{{ old("items.$i.quantity", $line['quantity']) }}" style="width:90px"></td>
                <td class="text-right"><input type="number" step="any" min="0" name="items[{{ $i }}][unit_cost]" value="{{ old("items.$i.unit_cost", $line['unit_cost']) }}" style="width:120px"></td>
                <td><input type="date" name="items[{{ $i }}][expires_on]" value="{{ old("items.$i.expires_on") }}"><input name="items[{{ $i }}][batch_number]" value="{{ old("items.$i.batch_number") }}" placeholder="No. batch" maxlength="64" style="width:100px"></td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
    @if($scan['total'])<p class="muted">Total di nota: Rp {{ number_format($scan['total'],0,',','.') }}</p>@endif
    @if(session('duplicate_invoice'))<label><input type="checkbox" name="confirm_duplicate" value="1"> Tetap buat meskipun nomor nota ini sudah tercatat</label>@endif
    <label><input type="checkbox" name="receive_now" value="1" @checked(old('receive_now'))> Barang sudah diterima: langsung setujui dan terima (stok bertambah, tagihan pemasok dibuat, jurnal tercatat)</label>
    <small class="muted">Produk baru dibuat dengan stok awal 0; stok masuk lewat penerimaan. Tanpa centang ini hanya dibuat draf PO.</small>
    <div style="display:flex;gap:10px;justify-content:flex-end"><button class="btn btn-primary">Simpan dari nota</button></div>
</form>
@endsection
