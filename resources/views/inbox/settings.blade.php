@extends('layouts.app')
@section('title','Pengaturan WhatsApp')
@section('crumb','Pengaturan WhatsApp')
@section('content')
@php $days = [1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam', 5 => 'Jum', 6 => 'Sab', 7 => 'Min']; $openDays = array_map('intval', explode(',', (string) ($setting->open_days ?? '1,2,3,4,5,6'))); @endphp
<div class="page-heading"><div><div class="eyebrow">KOTAK MASUK</div><h1>Pengaturan WhatsApp</h1><p>Hubungkan nomor bisnis lewat WhatsApp Cloud API resmi Meta. Biaya pesan dibayar langsung ke Meta oleh akun usaha ini.</p></div></div>
@if(session('success'))<div class="alert success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert error">{{ $errors->first() }}</div>@endif
<div class="detail-grid">
    <form method="post" action="{{ route('inbox.settings.save') }}" class="card section-card form-stack">@csrf
        <label>Phone number ID <span class="optional">angka dari WhatsApp &gt; API Setup</span><input name="phone_number_id" value="{{ old('phone_number_id', $setting->phone_number_id ?? '') }}" inputmode="numeric"></label>
        <label>Access token permanen <span class="optional">{{ $hasCredentials ? 'tersimpan, kosongkan jika tidak diganti' : 'wajib' }}</span><input type="password" name="access_token" autocomplete="off"></label>
        <label>App secret <span class="optional">{{ $hasCredentials ? 'tersimpan' : 'wajib, untuk memverifikasi pesan masuk' }}</span><input type="password" name="app_secret" autocomplete="off"></label>
        <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $setting->is_active ?? false))> Aktifkan kotak masuk WhatsApp</label>
        <hr>
        <div style="display:flex;gap:8px;flex-wrap:wrap"><label>Jam buka<input type="time" name="open_time" value="{{ old('open_time', $setting->open_time ?? '08:00') }}" required></label><label>Jam tutup<input type="time" name="close_time" value="{{ old('close_time', $setting->close_time ?? '17:00') }}" required></label>
        <label>Batas balas (menit)<input type="number" name="sla_minutes" min="1" max="1440" value="{{ old('sla_minutes', $setting->sla_minutes ?? 15) }}" required></label></div>
        <div style="display:flex;gap:10px;flex-wrap:wrap">@foreach($days as $number => $name)<label style="display:flex;gap:4px;align-items:center"><input type="checkbox" name="open_days[]" value="{{ $number }}" @checked(in_array($number, old('open_days', $openDays)))> {{ $name }}</label>@endforeach</div>
        <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="auto_reply_enabled" value="1" @checked(old('auto_reply_enabled', $setting->auto_reply_enabled ?? false))> Balas otomatis di luar jam buka (maksimal sekali per 12 jam per chat)</label>
        <label>Teks balasan otomatis<textarea name="auto_reply_text" rows="3" maxlength="1000">{{ old('auto_reply_text', $setting->auto_reply_text ?? '') }}</textarea></label>
        <button class="btn btn-primary">Simpan</button>
    </form>
    <div>
        <div class="card section-card"><div class="section-title"><h2>Cara menghubungkan</h2></div>
            <p class="muted">1. Di Meta for Developers buat app tipe Business dan tambahkan produk WhatsApp.<br>2. Salin Phone number ID, buat access token permanen (System User), dan salin App secret.<br>3. Di WhatsApp &gt; Configuration isi Callback URL dan Verify token di bawah, lalu subscribe ke field <b>messages</b>.<br>4. Uji dengan nomor tes sebelum memakai nomor asli.</p>
            <label>Callback URL<input readonly value="{{ $webhookUrl }}" onclick="this.select()"></label>
            <label>Verify token<input readonly value="{{ $verifyToken ?? 'Muncul setelah pengaturan disimpan pertama kali' }}" onclick="this.select()"></label>
            <p class="muted" style="margin-top:10px">Kunci disimpan terenkripsi. Balasan bebas hanya boleh dalam 24 jam sejak pesan terakhir pelanggan; di luar itu wajib template yang disetujui Meta. Nomor yang dipakai di API tidak bisa sekaligus dipakai di aplikasi WhatsApp Business biasa, kecuali memakai mode koeksistensi Meta.</p>
        </div>
        <div class="card section-card" style="margin-top:12px"><div class="section-title"><h2>Balasan cepat</h2></div>
            @forelse($quickReplies as $reply)
                <form method="post" action="{{ route('inbox.quick-replies.destroy', $reply->id) }}" style="display:flex;justify-content:space-between;gap:8px;margin-bottom:6px">@csrf @method('DELETE')<span><b>{{ $reply->title }}</b><br><span class="muted">{{ $reply->body }}</span></span><button class="btn btn-secondary">Hapus</button></form>
            @empty<p class="muted">Belum ada. Contoh: jam buka, alamat, ongkir.</p>@endforelse
            <form method="post" action="{{ route('inbox.quick-replies.store') }}" class="form-stack" style="margin-top:8px">@csrf
                <label>Judul<input name="title" maxlength="80" required></label>
                <label>Isi <span class="optional">boleh pakai {{ '{nama}' }} dan {{ '{toko}' }}</span><textarea name="body" rows="2" maxlength="1000" required></textarea></label>
                <button class="btn btn-secondary">Tambah</button>
            </form>
        </div>
    </div>
</div>
@endsection
