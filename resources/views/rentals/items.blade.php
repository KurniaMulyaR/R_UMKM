@extends('layouts.app')
@section('title','Daftar alat sewa')
@section('crumb','Sewa alat')
@section('content')
@php
    $rp = fn ($n) => 'Rp '.number_format((float) $n, 0, ',', '.');
    $lateLabels = ['none' => 'Tanpa denda', 'fixed' => 'Nominal tetap per periode', 'percent' => 'Persen dari tarif per periode'];
@endphp
<div class="page-heading"><div><div class="eyebrow">SEWA ALAT</div><h1>Daftar alat sewa</h1><p>Atur tarif, deposit, dan aturan denda per jenis alat. Setiap unit fisik punya kode sendiri.</p></div></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<details class="card form-card" style="margin-bottom:12px" @if($items->isEmpty() || $errors->any()) open @endif><summary><b>Tambah jenis alat</b></summary>
<form method="post" action="{{ route('rentals.items.store') }}">@csrf
@include('rentals._item-fields', ['item' => null, 'lateLabels' => $lateLabels])
<div class="form-grid"><label>Jumlah unit awal<input type="number" name="initial_units" min="0" max="100" value="{{ old('initial_units', 1) }}"></label></div>
<div class="form-actions"><button class="btn btn-primary">Simpan alat</button></div></form></details>
@forelse($items as $item)
<div class="card section-card" style="padding:16px;margin-bottom:12px">
<div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap"><div><b>{{ $item->name }}</b> <span class="muted">{{ $item->code }}@if($item->category) · {{ $item->category }}@endif @unless($item->is_active) · nonaktif @endunless</span>
<div class="muted">Tarif: jam {{ $item->rate_hour ? $rp($item->rate_hour) : '-' }} · hari {{ $item->rate_day ? $rp($item->rate_day) : '-' }} · minggu {{ $item->rate_week ? $rp($item->rate_week) : '-' }} · deposit {{ $rp($item->deposit_amount) }} · ganti rugi {{ $rp($item->replacement_value) }}</div></div></div>
<div class="table-wrap" style="margin-top:8px"><table><thead><tr><th>UNIT</th><th>NO. SERI</th><th>CATATAN</th><th>STATUS</th><th></th></tr></thead><tbody>
@forelse($units[$item->id] ?? [] as $unit)
<tr><td>{{ $unit->unit_code }}</td><td>{{ $unit->serial_number ?: '-' }}</td><td>{{ $unit->condition_note ?: '-' }}</td>
<td>@if(isset($busy[$unit->id]))Disewa ({{ $busy[$unit->id] }})@else{{ $statuses[$unit->status] ?? $unit->status }}@endif</td>
<td><form method="post" action="{{ route('rentals.units.status', $unit->id) }}" style="display:flex;gap:6px">@csrf @method('PATCH')<select name="status">@foreach($statuses as $key => $label)<option value="{{ $key }}" @selected($unit->status === $key)>{{ $label }}</option>@endforeach</select><input type="hidden" name="condition_note" value="{{ $unit->condition_note }}"><button class="btn btn-secondary">Ubah</button></form>
<form method="post" action="{{ route('rentals.units.asset', $unit->id) }}" style="display:flex;gap:6px;margin-top:6px">@csrf @method('PATCH')<select name="business_asset_id" aria-label="Aset terkait"><option value="">Tanpa aset</option>@foreach($assets as $asset)<option value="{{ $asset->id }}" @selected($unit->business_asset_id === $asset->id)>{{ $asset->code }} {{ $asset->name }}</option>@endforeach</select><button class="btn btn-secondary">Tautkan</button></form></td></tr>
@empty
<tr><td colspan="5" class="muted">Belum ada unit.</td></tr>
@endforelse
</tbody></table></div>
<form method="post" action="{{ route('rentals.units.store', $item->id) }}" class="form-grid" style="grid-template-columns:1fr 1fr 1fr auto;align-items:end;margin-top:8px">@csrf
<label>Kode unit <span class="optional">otomatis</span><input name="unit_code" maxlength="60"></label><label>Nomor seri<input name="serial_number" maxlength="120"></label><label>Catatan kondisi<input name="condition_note" maxlength="255"></label><button class="btn btn-secondary">Tambah unit</button></form>
<details style="margin-top:8px"><summary>Ubah tarif dan aturan</summary>
<form method="post" action="{{ route('rentals.items.update', $item->id) }}">@csrf @method('PUT')
@include('rentals._item-fields', ['item' => $item, 'lateLabels' => $lateLabels, 'editing' => true])
<div class="form-actions"><button class="btn btn-primary">Simpan perubahan</button></div></form></details>
</div>
@empty
<div class="card section-card"><div class="empty-state"><b>Belum ada alat sewa</b><span>Tambahkan jenis alat pertama di atas.</span></div></div>
@endforelse
@endsection
