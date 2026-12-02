@extends('layouts.app')
@section('title','Kelompok harga')
@section('crumb','Kelompok harga')
@section('content')
<div class="page-heading"><div><div class="eyebrow">DATA USAHA</div><h1>Kelompok harga</h1><p>Beri harga berbeda untuk reseller, anggota, atau pelanggan umum. Harga otomatis berubah di kasir saat pelanggan dipilih.</p></div></div>
<div class="card form-card" style="margin-bottom:20px"><h2>Kelompok baru</h2>
<form method="post" action="{{ route('price-groups.store') }}">@csrf<div class="form-grid">
<label>Nama kelompok<input name="name" maxlength="80" required placeholder="Reseller" value="{{ old('name') }}"></label>
<label>Diskon dari harga eceran (%)<input name="discount_percent" type="number" min="0" max="100" step="0.01" value="{{ old('discount_percent', 0) }}"></label></div>
@if($errors->any())<p class="field-error">{{ $errors->first() }}</p>@endif
<div class="form-actions"><button class="btn btn-primary">Buat kelompok</button></div></form></div>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>KELOMPOK</th><th>DISKON</th><th>HARGA KHUSUS</th><th>PELANGGAN</th></tr></thead><tbody>
@forelse($groups as $group)
<tr><td><a class="td-main" href="{{ route('price-groups.show', $group->id) }}">{{ $group->name }}</a></td><td>{{ rtrim(rtrim(number_format($group->discount_percent, 2, '.', ''), '0'), '.') ?: 0 }}%</td><td>{{ $group->overrides }} produk</td><td>{{ $group->members }}</td></tr>
@empty
<tr><td colspan="4"><div class="empty-state"><b>Belum ada kelompok</b><span>Pelanggan tanpa kelompok memakai harga eceran.</span></div></td></tr>
@endforelse
</tbody></table></div></div>
@endsection
