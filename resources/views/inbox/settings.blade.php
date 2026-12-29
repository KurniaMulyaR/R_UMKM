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
        <hr>
        <h3>Notifikasi ke pemilik</h3>
        <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="owner_notify_enabled" value="1" @checked(old('owner_notify_enabled', $setting->owner_notify_enabled ?? false))> Kabari pemilik lewat WhatsApp saat ada pesan baru</label>
        <div style="display:flex;gap:8px;flex-wrap:wrap"><label>Nomor pemilik/staf<input name="owner_notify_phone" value="{{ old('owner_notify_phone', $setting->owner_notify_phone ?? '') }}" placeholder="08123456789"></label>
        <label>Nama template utility<input name="owner_notify_template" value="{{ old('owner_notify_template', $setting->owner_notify_template ?? '') }}" placeholder="pesan_baru_masuk"></label>
        <label>Bahasa<input name="owner_notify_language" value="{{ old('owner_notify_language', $setting->owner_notify_language ?? 'id') }}" size="6"></label></div>
        <label>Hanya jika pesan mengandung kata <span class="optional">pisahkan koma, kosongkan untuk semua pesan</span><input name="owner_notify_keywords" value="{{ old('owner_notify_keywords', $setting->owner_notify_keywords ?? '') }}" placeholder="harga, stok, order"></label>
        <label>Jeda minimal antar notifikasi (menit)<input type="number" name="owner_notify_interval_minutes" min="1" max="1440" value="{{ old('owner_notify_interval_minutes', $setting->owner_notify_interval_minutes ?? 30) }}"></label>
        <p class="muted">Buat template kategori Utility di Meta dengan satu variabel di isi pesan, misalnya "Pesan baru dari pelanggan: &#123;&#123;1&#125;&#125;". Setiap notifikasi dikenai biaya per pesan dari Meta.</p>
        <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="digest_enabled" value="1" @checked(old('digest_enabled', $setting->digest_enabled ?? false))> Kirim email ringkasan tiap jam jika ada chat belum dibaca atau terlambat</label>
        <label>Email ringkasan<input type="email" name="digest_email" value="{{ old('digest_email', $setting->digest_email ?? '') }}"></label>
        <hr>
        <h3>Pengingat cicilan dan sewa</h3>
        <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="reminder_enabled" value="1" @checked(old('reminder_enabled', $setting->reminder_enabled ?? false))> Kirim pengingat otomatis lewat WhatsApp resmi (sekali per jadwal)</label>
        <div style="display:flex;gap:8px;flex-wrap:wrap"><label>Template cicilan<input name="reminder_installment_template" value="{{ old('reminder_installment_template', $setting->reminder_installment_template ?? 'pengingat_cicilan') }}"></label>
        <label>Template dokumen aset (garansi, pajak, STNK/KIR)<input name="reminder_asset_doc_template" value="{{ old('reminder_asset_doc_template', $setting->reminder_asset_doc_template ?? 'pengingat_dokumen_aset') }}"></label>
        <label>Template servis aset<input name="reminder_asset_template" value="{{ old('reminder_asset_template', $setting->reminder_asset_template ?? 'pengingat_servis_aset') }}"></label>
        <label>Template sewa<input name="reminder_rental_template" value="{{ old('reminder_rental_template', $setting->reminder_rental_template ?? 'pengingat_sewa') }}"></label>
        <label>Bahasa<input name="reminder_language" value="{{ old('reminder_language', $setting->reminder_language ?? 'id') }}" size="6"></label></div>
        <div style="display:flex;gap:8px;flex-wrap:wrap"><label>Cicilan: ingatkan H- (hari)<input type="number" name="reminder_installment_days_before" min="0" max="14" value="{{ old('reminder_installment_days_before', $setting->reminder_installment_days_before ?? 2) }}"></label>
        <label>Servis aset: ingatkan H- (hari)<input type="number" name="reminder_asset_days_before" min="0" max="14" value="{{ old('reminder_asset_days_before', $setting->reminder_asset_days_before ?? 3) }}"></label>
        <label>Sewa: ingatkan H- (hari)<input type="number" name="reminder_rental_days_before" min="0" max="14" value="{{ old('reminder_rental_days_before', $setting->reminder_rental_days_before ?? 1) }}"></label>
        <label>Kirim mulai jam<input type="number" name="reminder_send_hour" min="0" max="23" value="{{ old('reminder_send_hour', $setting->reminder_send_hour ?? 8) }}"></label></div>
        <p class="muted">Pengingat dikirim menjelang jatuh tempo, di hari jatuh tempo, dan sekali lagi bila terlambat (cicilan: 3 hari, sewa: 1 hari). Cicilan yang ditandai "tidak mampu bayar" tidak diingatkan otomatis. Pelanggan yang membalas STOP tidak akan dikirimi lagi (balas MULAI untuk mengaktifkan kembali). Pastikan pelanggan sudah setuju dihubungi lewat WhatsApp.</p>
        <hr>
        <h3>Instagram dan Facebook</h3>
        <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="meta_enabled" value="1" @checked(old('meta_enabled', $setting->meta_enabled ?? false))> Aktifkan DM dan komentar Instagram/Facebook</label>
        <label>Page access token <span class="optional">{{ $hasPageToken ? 'tersimpan, kosongkan jika tidak diganti' : 'wajib' }}</span><input type="password" name="page_access_token" autocomplete="off"></label>
        <div style="display:flex;gap:8px;flex-wrap:wrap"><label>Facebook Page ID<input name="fb_page_id" value="{{ old('fb_page_id', $setting->fb_page_id ?? '') }}" inputmode="numeric"></label>
        <label>Instagram account ID<input name="ig_account_id" value="{{ old('ig_account_id', $setting->ig_account_id ?? '') }}" inputmode="numeric"></label></div>
        <p class="muted">Memakai app Meta dan App secret yang sama dengan WhatsApp. Butuh izin pesan dan komentar yang lolos App Review.</p>
        <hr>
        <h3>Saran balasan AI</h3>
        <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="ai_enabled" value="1" @checked(old('ai_enabled', $setting->ai_enabled ?? false))> Aktifkan tombol "Saran balasan AI" di chat</label>
        <label>Claude API key <span class="optional">{{ $hasAiKey ? 'tersimpan, kosongkan jika tidak diganti' : 'dari console.anthropic.com' }}</span><input type="password" name="ai_api_key" autocomplete="off"></label>
        <p class="muted">Draf hanya mengisi kotak balasan; staf harus membaca dan mengirimnya sendiri. Isi percakapan terakhir dikirim ke Anthropic memakai kunci Anda, dan biayanya masuk tagihan akun Anthropic Anda.</p>
        <button class="btn btn-primary">Simpan</button>
    </form>
    <div>
        <div class="card section-card"><div class="section-title"><h2>Cara menghubungkan</h2></div>
            <p class="muted">1. Di Meta for Developers buat app tipe Business dan tambahkan produk WhatsApp.<br>2. Salin Phone number ID, buat access token permanen (System User), dan salin App secret.<br>3. Di WhatsApp &gt; Configuration isi Callback URL dan Verify token di bawah, lalu subscribe ke field <b>messages</b>. Untuk Instagram/Facebook pakai Callback URL khusus di bawah, subscribe ke messages dan comments (Instagram) atau messages dan feed (Page).<br>4. Uji dengan nomor tes sebelum memakai nomor asli.</p>
            <label>Callback URL<input readonly value="{{ $webhookUrl }}" onclick="this.select()"></label>
            <label>Callback URL Instagram &amp; Facebook<input readonly value="{{ $metaWebhookUrl }}" onclick="this.select()"></label>
            <label>Verify token<input readonly value="{{ $verifyToken ?? 'Muncul setelah pengaturan disimpan pertama kali' }}" onclick="this.select()"></label>
            <p class="muted" style="margin-top:10px">Kunci disimpan terenkripsi. Balasan bebas hanya boleh dalam 24 jam sejak pesan terakhir pelanggan; di luar itu wajib template yang disetujui Meta. Nomor yang dipakai di API tidak bisa sekaligus dipakai di aplikasi WhatsApp Business biasa, kecuali memakai mode koeksistensi Meta.</p>
        </div>
        <div class="card section-card" style="margin-top:12px"><div class="section-title"><h2>Template untuk didaftarkan ke Meta</h2></div>
            <p class="muted">Daftarkan di WhatsApp Manager &gt; Message templates, kategori <b>Utility</b>, bahasa Indonesia, dengan nama dan isi persis seperti ini. Persetujuan biasanya beberapa menit sampai 24 jam.</p>
            @foreach($templateTexts as $templateName => $templateText)
                <label>{{ $templateName }}<textarea readonly rows="4" onclick="this.select()">{{ $templateText }}</textarea></label>
            @endforeach
            <p class="muted">Variabel cicilan: nama, nama toko, angsuran ke, nomor akad, jumlah, keterangan jatuh tempo. Variabel sewa: nama, nama toko, alat, nomor sewa, keterangan batas kembali.</p>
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
