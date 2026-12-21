@php $e = $employee ?? null; $ptkpOptions = array_keys(\App\Support\PayrollRates::all()['ptkp']); @endphp
<input type="hidden" name="tax_section" value="1">
<div class="form-grid">
    <label>Status kerja<select name="employment_type">@foreach(['tetap' => 'Tetap', 'kontrak' => 'Kontrak', 'harian' => 'Harian (PPh 21 manual)', 'paruh_waktu' => 'Paruh waktu'] as $value => $label)<option value="{{ $value }}" @selected(old('employment_type', $e->employment_type ?? 'tetap') === $value)>{{ $label }}</option>@endforeach</select></label>
    <label>Status PTKP<select name="ptkp_status">@foreach($ptkpOptions as $status)<option value="{{ $status }}" @selected(old('ptkp_status', $e->ptkp_status ?? 'TK/0') === $status)>{{ $status }}</option>@endforeach</select></label>
    <label>NPWP / NIK <span class="optional">kosong = tarif PPh 21 +20%</span><input name="npwp" maxlength="32" value="{{ old('npwp', $e->npwp ?? '') }}"></label>
    <label>No. BPJS Kesehatan <span class="optional">opsional</span><input name="bpjs_kesehatan_number" maxlength="32" value="{{ old('bpjs_kesehatan_number', $e->bpjs_kesehatan_number ?? '') }}"></label>
    <label>No. BPJS Ketenagakerjaan <span class="optional">opsional</span><input name="bpjs_tk_number" maxlength="32" value="{{ old('bpjs_tk_number', $e->bpjs_tk_number ?? '') }}"></label>
    <label style="flex-direction:row;gap:8px;align-items:center"><input type="checkbox" name="bpjs_kesehatan_enrolled" value="1" @checked(old('bpjs_kesehatan_enrolled', $e->bpjs_kesehatan_enrolled ?? false))> Ikut BPJS Kesehatan</label>
    <label style="flex-direction:row;gap:8px;align-items:center"><input type="checkbox" name="bpjs_tk_enrolled" value="1" @checked(old('bpjs_tk_enrolled', $e->bpjs_tk_enrolled ?? false))> Ikut BPJS Ketenagakerjaan (JHT, JP, JKK, JKM)</label>
</div>
