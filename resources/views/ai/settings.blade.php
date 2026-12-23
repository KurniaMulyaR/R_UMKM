@extends('layouts.app')
@section('title','Pengaturan Asisten AI')
@section('crumb','Asisten AI')
@section('content')
<div class="page-heading"><div><div class="eyebrow">ASISTEN AI</div><h1>Pengaturan</h1><p>Memakai kunci API Claude milik usaha ini, jadi biaya pemakaian ditagih langsung ke akun Anthropic Anda.</p></div>
    <a class="btn btn-secondary" href="{{ route('ai.index') }}">Kembali</a></div>
@if(session('success'))<div class="alert success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert error">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ route('ai.settings.save') }}" class="card form-card">@csrf @method('put')
    <div class="form-grid">
        <label style="flex-direction:row;gap:8px;align-items:center"><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $setting->enabled ?? false))> Aktifkan Asisten AI untuk pemilik dan manajer</label>
        <label>Kunci API Claude <span class="optional">{{ ($setting->api_key ?? null) ? 'tersimpan (berakhir ...'.$setting->key_hint.'), kosongkan jika tidak diganti' : 'jika kosong, dipakai kunci AI kotak masuk bila sudah aktif' }}</span><input type="password" name="api_key" autocomplete="off"></label>
        <label style="flex-direction:row;gap:8px;align-items:center"><input type="checkbox" name="summary_daily" value="1" @checked(old('summary_daily', $setting->summary_daily ?? false))> Ringkasan harian otomatis (dibuat setelah pukul 21.00)</label>
        <label style="flex-direction:row;gap:8px;align-items:center"><input type="checkbox" name="summary_weekly" value="1" @checked(old('summary_weekly', $setting->summary_weekly ?? false))> Ringkasan mingguan otomatis (Senin pagi, untuk Senin sampai Minggu lalu)</label>
        <label>Kirim ringkasan ke email <span class="optional">opsional, kosong berarti hanya tampil di aplikasi</span><input type="email" name="summary_email" value="{{ old('summary_email', $setting->summary_email ?? '') }}"></label>
        <label>Model<select name="model">@foreach($models as $key => $label)<option value="{{ $key }}" @selected(old('model', $setting->model ?? 'claude-sonnet-5-5') === $key)>{{ $label }}</option>@endforeach</select></label>
    </div>
    <div class="form-actions"><button class="btn btn-primary">Simpan</button></div>
</form>
<div class="card section-card"><h2>Pemakaian bulan ini</h2>
    <p>Pertanyaan berhasil: <strong>{{ number_format($used, 0, ',', '.') }}</strong> dari kuota paket <strong>{{ number_format($quota, 0, ',', '.') }}</strong>. Pertanyaan yang gagal tidak dihitung ({{ (int) $monthly->failed }} gagal).</p>
    <p class="muted">Ringkasan otomatis tidak memotong kuota pertanyaan, tapi memakai token. Bila AI mati atau gagal, ringkasan teks biasa tetap dibuat dari angka yang sama.</p>
    <p class="muted">Token terpakai: {{ number_format((int) $monthly->input_tokens, 0, ',', '.') }} masuk, {{ number_format((int) $monthly->output_tokens, 0, ',', '.') }} keluar. AI hanya membaca data usaha ini dan tidak mengirim data pribadi pelanggan.</p>
</div>
@endsection
