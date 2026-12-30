@extends('layouts.app')
@section('title','Layanan SEO & domain')
@section('content')
<div class="page-heading"><div><div class="eyebrow">TOKO ONLINE</div><h1>Layanan SEO &amp; domain</h1><p>Bantuan agar toko mudah ditemukan di Google dan punya alamat sendiri. Kami membantu pengerjaannya, bukan menjamin peringkat.</p></div>
    <a class="btn btn-secondary" href="{{ route('site.edit') }}">Kembali ke halaman toko</a></div>
@if($errors->any())<div class="alert">{{ $errors->first() }}</div>@endif

@foreach($expiring as $d)<div class="alert">Domain <b>{{ $d->domain }}</b> {{ \Illuminate\Support\Carbon::parse($d->expires_on)->isPast() ? 'sudah kedaluwarsa' : 'kedaluwarsa pada '.\Illuminate\Support\Carbon::parse($d->expires_on)->format('d M Y') }}. Perpanjang agar toko tetap bisa dibuka.</div>@endforeach

<div class="card form-card" style="margin-bottom:20px"><h2>Saran teks SEO dari AI</h2>
    <p class="optional">AI menulis usulan slogan, tentang toko, dan deskripsi produk yang masih kosong. Tidak ada yang tersimpan sebelum Anda memeriksa dan menyetujuinya. Dihitung sebagai satu pertanyaan AI.</p>
    @if($suggestion)
        <form method="post" action="{{ route('site.services.apply') }}">@csrf
            @if($suggestion['tagline'])<label><input type="checkbox" name="apply_tagline" value="1" checked> Slogan<input name="tagline" maxlength="160" value="{{ $suggestion['tagline'] }}"></label>@endif
            @if($suggestion['about'])<label><input type="checkbox" name="apply_about" value="1" checked> Tentang toko<textarea name="about" rows="4" maxlength="800">{{ $suggestion['about'] }}</textarea></label>@endif
            @foreach($suggestion['products'] as $i => $p)
                <input type="hidden" name="products[{{ $i }}][id]" value="{{ $p['id'] }}">
                <label><input type="checkbox" name="products[{{ $i }}][apply]" value="1" checked> {{ $p['name'] }}<textarea name="products[{{ $i }}][description]" rows="2" maxlength="300">{{ $p['description'] }}</textarea></label>
            @endforeach
            <div class="form-actions"><button class="btn btn-primary">Simpan yang dicentang</button></div></form>
    @else
        <form method="post" action="{{ route('site.services.suggest') }}">@csrf<button class="btn btn-primary">Minta saran AI</button></form>
    @endif</div>

<div class="card form-card" style="margin-bottom:20px"><h2>Panduan Google</h2>
    <ol><li>Buat atau klaim profil usaha di Google Business Profile (business.google.com) dengan nama, alamat, dan jam buka yang sama seperti di toko ini.</li>
        <li>Daftarkan toko di Google Search Console (search.google.com/search-console), lalu verifikasi domain atau alamat toko.</li>
        <li>Kirim sitemap: <code>{{ $sitemapUrl }}</code></li>
        <li>Pastikan halaman sudah diterbitkan dan skor SEO di halaman toko di atas 80.</li></ol>
    <p class="optional">Pengiriman sitemap otomatis ke Google belum tersedia; langkah 3 dilakukan manual.</p></div>

<div class="card form-card" style="margin-bottom:20px"><h2>Bantuan berbayar</h2>
    @foreach(['seo_setup', 'seo_content', 'seo_monthly_report'] as $type)
        <form method="post" action="{{ route('site.services.request') }}" style="margin-bottom:10px">@csrf<input type="hidden" name="type" value="{{ $type }}">
            <b>{{ $types[$type] }}</b> <input name="note" maxlength="500" placeholder="Catatan (opsional)"> <button class="btn btn-secondary">Minta penawaran</button></form>
    @endforeach</div>

<div class="card form-card" style="margin-bottom:20px"><h2>Beli domain lewat R Kasir</h2>
    <p class="optional">Domain didaftarkan atas nama Anda sebagai pemilik. Data identitas disimpan terenkripsi, hanya dipakai untuk pendaftaran, dan dihapus setelah selesai.</p>
    <form method="post" action="{{ route('site.services.request') }}">@csrf<input type="hidden" name="type" value="domain_purchase">
        <label>Nama domain<input name="domain" placeholder="tokoanda.com" required maxlength="190"></label>
        <label>Nama pemilik (sesuai KTP/NPWP)<input name="name" required maxlength="120"></label>
        <label>NIK atau NPWP<input name="id_number" required maxlength="30" autocomplete="off"></label>
        <label>Alamat<input name="address" required maxlength="300"></label>
        <label>Telepon<input name="phone" required maxlength="24"></label>
        <label><input type="checkbox" name="consent" value="1" required> Saya setuju data ini dipakai untuk mendaftarkan domain atas nama saya.</label>
        <div class="form-actions"><button class="btn btn-primary">Ajukan pembelian domain</button></div></form></div>

<div class="card form-card" style="margin-bottom:20px"><h2>Email bisnis</h2>
    <p class="optional">Alamat email dengan nama domain Anda (mis. info@tokoanda.com). Tim kami menyiapkan kotak surat dan catatan DNS-nya; biaya dikonfirmasi lewat penawaran.</p>
    @if($domains->isEmpty())<p>Tambahkan atau beli domain dulu agar bisa memesan email bisnis.</p>
    @else<form method="post" action="{{ route('site.services.request') }}">@csrf<input type="hidden" name="type" value="email_addon">
        <label>Domain<select name="domain_id" required>@foreach($domains as $d)<option value="{{ $d->id }}">{{ $d->domain }}</option>@endforeach</select></label>
        <label>Nama kotak surat yang diinginkan <span class="optional">pisahkan dengan koma, mis. info, admin</span><input name="mailboxes" required maxlength="200"></label>
        <div class="form-actions"><button class="btn btn-primary">Minta penawaran email</button></div></form>@endif</div>

@if($domains->isNotEmpty())
<div class="card form-card" style="margin-bottom:20px"><h2>Domain Anda</h2>
    @foreach($domains as $d)<form method="post" action="{{ route('site.services.domain', $d->id) }}" style="margin-bottom:8px">@csrf @method('PUT')
        <b>{{ $d->domain }}</b> ({{ $d->source === 'purchased' ? 'dibeli lewat R Kasir' : 'domain sendiri' }}) <input name="registrar" value="{{ $d->registrar }}" placeholder="Registrar" maxlength="60"> <input type="date" name="expires_on" value="{{ $d->expires_on }}"> <button class="btn btn-secondary">Simpan</button></form>@endforeach</div>
@endif

<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>PERMINTAAN</th><th>STATUS</th><th>HARGA</th><th></th></tr></thead><tbody>
    @forelse($requests as $r)<tr><td>{{ $types[$r->type] ?? $r->type }}</td><td>{{ $statuses[$r->status] ?? $r->status }}</td><td>{{ $r->quoted_price !== null ? 'Rp '.number_format($r->quoted_price, 0, ',', '.') : '-' }}</td>
        <td>@if($r->status === 'new')<form method="post" action="{{ route('site.services.cancel', $r->id) }}">@csrf<button class="btn btn-secondary">Batalkan</button></form>@endif</td></tr>
    @empty<tr><td colspan="4"><div class="empty-state"><b>Belum ada permintaan</b></div></td></tr>@endforelse</tbody></table></div></div>
@endsection
