@extends('layouts.app')
@section('title','Pengaturan pajak dan BPJS')
@section('crumb','Payroll')
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.'); @endphp
<div class="page-heading"><div><div class="eyebrow">PAYROLL</div><h1>Pajak dan BPJS</h1><p>Hitung iuran BPJS dan PPh 21 otomatis di payroll. Keduanya mati sampai Anda aktifkan.</p></div>
    <a class="btn btn-secondary" href="{{ route('payroll.index') }}">Kembali</a></div>
<form method="post" action="{{ route('payroll.settings.save') }}" class="card form-card">@csrf @method('put')
    <div class="form-grid">
        <label style="flex-direction:row;gap:8px;align-items:center"><input type="checkbox" name="bpjs_enabled" value="1" @checked(old('bpjs_enabled', $settings['bpjs_enabled']))> Hitung iuran BPJS (untuk karyawan yang ditandai ikut)</label>
        <label style="flex-direction:row;gap:8px;align-items:center"><input type="checkbox" name="pph21_enabled" value="1" @checked(old('pph21_enabled', $settings['pph21_enabled']))> Hitung PPh 21 (TER Jan-Nov, Pasal 17 Desember)</label>
        <label style="flex-direction:row;gap:8px;align-items:center"><input type="checkbox" name="employer_premium_taxable" value="1" @checked(old('employer_premium_taxable', $settings['employer_premium_taxable']))> Premi BPJS Kesehatan, JKK, dan JKM yang dibayar perusahaan masuk penghasilan bruto kena pajak</label>
        <label>Tarif JKK perusahaan (sesuai kelompok risiko)<select name="jkk_rate">@foreach($jkkOptions as $option)<option value="{{ $option }}" @selected((float) old('jkk_rate', $settings['jkk_rate']) === (float) $option)>{{ rtrim(rtrim(number_format((float) $option, 2, ',', ''), '0'), ',') }}%</option>@endforeach</select></label>
        <label>Upah minimum (UMK/UMP) untuk peringatan <span class="optional">opsional</span><input type="number" name="umk" min="0" step="1" value="{{ old('umk', (int) $settings['umk']) }}"></label>
    </div>
    <div class="form-actions"><button class="btn btn-primary">Simpan</button></div>
</form>
<div class="card section-card"><h2>Tarif yang dipakai</h2>
    <p class="muted">Angka ini dikelola pengelola platform dan bisa diperbarui tanpa perubahan kode. Cocokkan dengan konsultan pajak atau HR sebelum dipakai membayar gaji.</p>
    <div class="table-wrap"><table><thead><tr><th>PROGRAM</th><th class="text-right">KARYAWAN</th><th class="text-right">PERUSAHAAN</th><th class="text-right">BATAS UPAH IURAN</th></tr></thead><tbody>
    @foreach(['kesehatan' => 'BPJS Kesehatan', 'jht' => 'JHT', 'jp' => 'JP', 'jkm' => 'JKM'] as $key => $label)
        <tr><td class="td-main">{{ $label }}</td><td class="text-right">{{ $rates['bpjs'][$key]['employee'] }}%</td><td class="text-right">{{ $rates['bpjs'][$key]['company'] }}%</td><td class="money text-right">{{ ($rates['bpjs'][$key]['wage_cap'] ?? null) === null ? 'Tanpa batas' : $rp($rates['bpjs'][$key]['wage_cap']) }}</td></tr>
    @endforeach
    </tbody></table></div>
    <p class="muted" style="margin-top:12px">Dasar upah iuran adalah gaji pokok ditambah tunjangan tetap. PTKP: @foreach($rates['ptkp'] as $status => $amount){{ $status }} {{ $rp($amount) }}{{ ! $loop->last ? ' · ' : '' }}@endforeach.</p>
    <p class="muted">Batasan: pelaporan resmi (bukti potong, SPT, e-Bupot) tetap dilakukan sendiri; sistem menyediakan ekspor CSV per payroll. Pekerja harian memakai PPh 21 manual.</p>
</div>
@endsection
