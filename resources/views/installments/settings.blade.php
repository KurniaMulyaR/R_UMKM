@extends('layouts.app')
@section('title','Pengaturan cicilan')
@section('crumb','Cicilan syariah')
@section('content')
@php
    $rows = old('schemes') ?: collect($settings['schemes'])->map(fn ($margin, $months) => ['months' => $months, 'margin' => $margin + 0])->values()->all();
    while (count($rows) < 10) { $rows[] = ['months' => '', 'margin' => '']; }
@endphp
<div class="page-heading"><div><div class="eyebrow">CICILAN SYARIAH</div><h1>Pengaturan cicilan</h1><p>Margin per tahun dikunci di akad saat pengajuan dibuat, jadi perubahan di sini tidak mengubah akad yang sudah ada.</p></div><a class="btn btn-secondary" href="{{ route('installments.index') }}">← Akad cicilan</a></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<form method="post" action="{{ route('installments.settings.save') }}" class="card form-card">@csrf @method('PUT')
<h2>Tenor dan margin</h2><p class="muted">Tenor 6 sampai 60 bulan. Baris kosong diabaikan. Margin dihitung flat dari pokok pembiayaan: pokok × margin per tahun × tenor ÷ 12.</p>
@foreach($rows as $i => $row)
<div class="form-grid" style="grid-template-columns:1fr 1fr;margin-bottom:4px"><label>Tenor (bulan)<input type="number" name="schemes[{{ $i }}][months]" min="6" max="60" value="{{ $row['months'] }}"></label><label>Margin per tahun (%)<input type="number" name="schemes[{{ $i }}][margin]" min="0" max="100" step="any" value="{{ $row['margin'] }}"></label></div>
@endforeach
<h2 style="margin-top:20px">Aturan lain</h2>
<div class="form-grid">
<label>Uang muka minimum (% dari harga)<input type="number" name="min_dp_percent" min="0" max="90" step="any" value="{{ old('min_dp_percent', $settings['min_dp_percent'] + 0) }}"></label>
<label>Potongan margin pelunasan dipercepat (%)<input type="number" name="early_discount_percent" min="0" max="100" step="any" value="{{ old('early_discount_percent', $settings['early_discount_percent'] + 0) }}"></label>
<label><span><input type="checkbox" name="show_in_catalog" value="1" @checked(old('show_in_catalog', $settings['show_in_catalog']))> Tampilkan simulasi cicilan di halaman produk toko online</span></label>
<label><span><input type="checkbox" name="fine_enabled" value="1" @checked(old('fine_enabled', $settings['fine_enabled']))> Aktifkan denda keterlambatan</span></label>
<label>Denda per cicilan terlambat (Rp)<input type="number" name="fine_amount" min="0" step="any" value="{{ old('fine_amount', $settings['fine_amount'] + 0) }}"></label>
</div>
<p class="muted">Denda tidak pernah otomatis: hanya bisa dikenakan pada cicilan yang lewat jatuh tempo dan ditandai "mampu tetapi menunda". Dananya dicatat terpisah sebagai dana sosial, bukan pendapatan. Perlakuan final sebaiknya dikonfirmasi ke ahli syariah.</p>
<div class="form-actions"><button class="btn btn-primary">Simpan pengaturan</button></div></form>
@endsection
