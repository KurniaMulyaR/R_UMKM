@extends('layouts.app')
@section('title', $group->name)
@section('crumb','Kelompok harga')
@section('content')
<div class="page-heading"><div><div class="eyebrow">KELOMPOK HARGA</div><h1>{{ $group->name }}</h1><p>Harga khusus menimpa diskon persen. Satuan jual lain memakai diskon persen dari harga eceran satuan itu.</p></div><a class="btn btn-secondary" href="{{ route('price-groups.index') }}">Semua kelompok</a></div>
<div class="card form-card" style="margin-bottom:20px"><h2>Pengaturan</h2>
<form method="post" action="{{ route('price-groups.update', $group->id) }}">@csrf @method('PUT')<div class="form-grid">
<label>Nama<input name="name" maxlength="80" required value="{{ old('name', $group->name) }}"></label>
<label>Diskon dari harga eceran (%)<input name="discount_percent" type="number" min="0" max="100" step="0.01" value="{{ old('discount_percent', $group->discount_percent) }}"></label></div>
@if($errors->any())<p class="field-error">{{ $errors->first() }}</p>@endif
<div class="form-actions"><button class="btn btn-primary">Simpan</button></div></form>
<form method="post" action="{{ route('price-groups.destroy', $group->id) }}" onsubmit="return confirm('Hapus kelompok ini? Pelanggan kembali ke harga umum.')" style="margin-top:8px">@csrf @method('DELETE')<button class="btn btn-secondary">Hapus kelompok</button></form></div>
<div class="card form-card" style="margin-bottom:20px"><h2>Harga khusus per produk</h2>
<form method="post" action="{{ route('price-groups.overrides.store', $group->id) }}">@csrf<div class="form-grid">
<label>Produk<select name="product_variant_id" required><option value="">Pilih produk</option>@foreach($variants as $variant)<option value="{{ $variant->id }}">{{ $variant->name }}{{ $variant->variant_name !== 'Default' ? ' — '.$variant->variant_name : '' }}</option>@endforeach</select></label>
<label>Harga (Rp, satuan dasar)<input name="price" type="number" min="0" step="1" required></label></div>
<div class="form-actions"><button class="btn btn-primary">Simpan harga</button></div></form>
<div class="table-wrap" style="margin-top:12px"><table><thead><tr><th>PRODUK</th><th>HARGA</th><th></th></tr></thead><tbody>
@forelse($overrides as $override)
<tr><td>{{ $override->name }}{{ $override->variant_name !== 'Default' ? ' — '.$override->variant_name : '' }}</td><td>Rp {{ number_format($override->price, 0, ',', '.') }}</td><td><form method="post" action="{{ route('price-groups.overrides.destroy', [$group->id, $override->id]) }}">@csrf @method('DELETE')<button class="btn btn-secondary">Hapus</button></form></td></tr>
@empty<tr><td colspan="3" class="muted">Belum ada harga khusus. Produk lain memakai diskon persen.</td></tr>@endforelse
</tbody></table></div></div>
<div class="card form-card"><h2>Pelanggan di kelompok ini</h2>
<form method="post" action="{{ route('price-groups.members.store', $group->id) }}">@csrf<div class="form-grid"><label>Tambah pelanggan<select name="customer_id" required><option value="">Pilih pelanggan</option>@foreach($candidates as $customer)<option value="{{ $customer->id }}">{{ $customer->name }}</option>@endforeach</select></label></div><div class="form-actions"><button class="btn btn-primary">Tambahkan</button></div></form>
<div class="table-wrap" style="margin-top:12px"><table><thead><tr><th>NAMA</th><th>HP</th><th></th></tr></thead><tbody>
@forelse($members as $member)
<tr><td>{{ $member->name }}</td><td>{{ $member->phone ?: '—' }}</td><td><form method="post" action="{{ route('price-groups.members.destroy', [$group->id, $member->id]) }}">@csrf @method('DELETE')<button class="btn btn-secondary">Keluarkan</button></form></td></tr>
@empty<tr><td colspan="3" class="muted">Belum ada pelanggan.</td></tr>@endforelse
</tbody></table></div></div>
@endsection
