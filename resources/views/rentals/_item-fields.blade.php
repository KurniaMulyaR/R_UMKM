@php $editing = $editing ?? false; $v = fn ($key, $default = '') => old($key, $item->$key ?? $default); @endphp
<div class="form-grid">
@unless($editing)<label>Kode <span class="optional">otomatis</span><input name="code" maxlength="40" value="{{ old('code') }}"></label>@endunless
<label>Nama alat<input name="name" required maxlength="160" value="{{ $v('name') }}"></label>
<label>Kategori<input name="category" maxlength="80" value="{{ $v('category') }}"></label>
<label>Tarif per jam<input type="number" name="rate_hour" min="0" step="any" value="{{ $v('rate_hour') }}"></label>
<label>Tarif per hari<input type="number" name="rate_day" min="0" step="any" value="{{ $v('rate_day') }}"></label>
<label>Tarif per minggu<input type="number" name="rate_week" min="0" step="any" value="{{ $v('rate_week') }}"></label>
<label>Deposit<input type="number" name="deposit_amount" min="0" step="any" value="{{ $v('deposit_amount', 0) }}"></label>
<label>Nilai ganti rugi<input type="number" name="replacement_value" min="0" step="any" value="{{ $v('replacement_value', 0) }}"></label>
<label>Biaya pembersihan<input type="number" name="cleaning_fee" min="0" step="any" value="{{ $v('cleaning_fee', 0) }}"></label>
<label>Denda terlambat<select name="late_fee_type">@foreach($lateLabels as $key => $label)<option value="{{ $key }}" @selected($v('late_fee_type', 'none') === $key)>{{ $label }}</option>@endforeach</select></label>
<label>Nilai denda (Rp atau %)<input type="number" name="late_fee_value" min="0" step="any" value="{{ $v('late_fee_value', 0) }}"></label>
<label>Masa tenggang (menit)<input type="number" name="late_grace_minutes" min="0" value="{{ $v('late_grace_minutes', 0) }}"></label>
<label>Batas maksimal denda (Rp)<input type="number" name="late_fee_max" min="0" step="any" value="{{ $v('late_fee_max') }}"></label>
@if($editing)<label>Aktif<select name="is_active"><option value="1" @selected($item->is_active)>Aktif</option><option value="0" @selected(! $item->is_active)>Nonaktif</option></select></label>@endif
</div>
