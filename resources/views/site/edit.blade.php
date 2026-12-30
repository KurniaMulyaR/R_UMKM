@extends('layouts.app')
@section('title','Landing page, SEO & domain')
@section('crumb','Landing page toko')
@section('content')
@php $blockLabels = \App\Support\SiteBuilder::BLOCKS; @endphp
<div class="page-heading"><div><div class="eyebrow">LAYANAN USAHA</div><h1>Landing page, SEO & domain</h1>
    <p>Susun halaman toko dari blok siap pakai. Perubahan masuk draf dulu; pengunjung baru melihatnya setelah Anda menerbitkan.</p></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap"><a class="btn btn-secondary" href="{{ route('site.preview') }}" target="_blank" rel="noopener">Pratinjau draf</a>
        <a class="btn btn-secondary" href="{{ $publicUrl }}" target="_blank" rel="noopener">Halaman publik</a></div></div>

<div class="card form-card" style="margin-bottom:20px"><h2>Status</h2>
    <p>@if($publishedAt)Terakhir terbit {{ \Illuminate\Support\Carbon::parse($publishedAt)->timezone($tenant->timezone)->format('d M Y H:i') }}.@else Belum pernah diterbitkan; pengunjung melihat tampilan bawaan template.@endif
        @if($hasUnpublished) <b>Ada perubahan draf yang belum diterbitkan.</b>@endif</p>
    <form method="post" action="{{ route('site.publish') }}">@csrf<button class="btn btn-primary">Terbitkan halaman</button></form></div>

<form method="post" action="{{ route('site.update') }}" enctype="multipart/form-data">@csrf @method('PUT')
<button type="submit" tabindex="-1" aria-hidden="true" style="display:none">Simpan draf</button>
<div class="card form-card" style="margin-bottom:20px"><h2>Template dan desain</h2>
    <div class="form-grid">
        <label>Template<select name="template">@foreach(\App\Support\SiteBuilder::TEMPLATES as $key => $spec)<option value="{{ $key }}" @selected($draft['template'] === $key)>{{ $spec['label'] }}</option>@endforeach</select></label>
        <label>Warna merek<input type="color" name="brand_color" value="{{ $draft['brand_color'] }}"></label>
        <label>Huruf<select name="font">@foreach(\App\Support\SiteBuilder::FONTS as $key => $font)<option value="{{ $key }}" @selected($draft['font'] === $key)>{{ $font['label'] }}</option>@endforeach</select></label>
        <label>Gaya tombol<select name="button_style">@foreach(\App\Support\SiteBuilder::BUTTON_STYLES as $key => $label)<option value="{{ $key }}" @selected($draft['button_style'] === $key)>{{ $label }}</option>@endforeach</select></label>
    </div>
    <p class="optional">Mengganti template menerapkan susunan blok, warna, dan huruf bawaannya. Slogan, promo, testimoni, FAQ, dan gambar Anda tetap.</p>
</div>

<div class="card form-card" style="margin-bottom:20px"><h2>Susunan blok</h2>
    <div class="table-wrap"><table><thead><tr><th>URUTAN</th><th>BLOK</th><th>TAMPIL</th></tr></thead><tbody id="block-rows">
    @foreach($draft['blocks'] as $i => $block)
        <tr draggable="true" data-block-row><td><span class="drag-handle" title="Seret untuk mengurutkan" style="cursor:grab;margin-right:6px" aria-hidden="true">⠿</span><button class="btn btn-secondary" name="move" value="{{ $block['type'] }}:up" @disabled($loop->first)>Naik</button> <button class="btn btn-secondary" name="move" value="{{ $block['type'] }}:down" @disabled($loop->last)>Turun</button></td>
            <td>{{ $blockLabels[$block['type']] }}<input type="hidden" name="blocks[{{ $i }}][type]" value="{{ $block['type'] }}"></td>
            <td><input type="hidden" name="blocks[{{ $i }}][visible]" value="0"><input type="checkbox" name="blocks[{{ $i }}][visible]" value="1" @checked($block['visible'])></td></tr>
    @endforeach
    </tbody></table></div>
    <p class="optional">Seret baris untuk mengubah urutan, atau pakai tombol Naik dan Turun. Klik Simpan draf setelah selesai.</p></div>
<script>
(function () {
    var body = document.getElementById('block-rows'), dragged = null;
    if (!body) { return; }
    function renumber() {
        Array.prototype.forEach.call(body.querySelectorAll('tr[data-block-row]'), function (row, index) {
            Array.prototype.forEach.call(row.querySelectorAll('input[name^="blocks["]'), function (input) { input.name = input.name.replace(/^blocks\[\d+\]/, 'blocks[' + index + ']'); });
            var up = row.querySelector('button[value$=":up"]'), down = row.querySelector('button[value$=":down"]');
            if (up) { up.disabled = index === 0; } if (down) { down.disabled = index === body.children.length - 1; }
        });
    }
    body.addEventListener('dragstart', function (e) { dragged = e.target.closest('tr[data-block-row]'); if (dragged) { e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', 'block'); dragged.style.opacity = '.5'; } });
    body.addEventListener('dragend', function () { if (dragged) { dragged.style.opacity = ''; } dragged = null; renumber(); });
    body.addEventListener('dragover', function (e) {
        e.preventDefault();
        var target = e.target.closest('tr[data-block-row]');
        if (!dragged || !target || target === dragged) { return; }
        var rect = target.getBoundingClientRect(), after = (e.clientY - rect.top) > rect.height / 2;
        body.insertBefore(dragged, after ? target.nextSibling : target);
    });
})();
</script>

<div class="card form-card" style="margin-bottom:20px"><h2>Isi halaman</h2>
    <div class="form-grid">
        <label>Judul promo <span class="optional">opsional</span><input name="promo_title" maxlength="80" value="{{ old('promo_title', $draft['promo_title']) }}"></label>
        <label>Isi promo <span class="optional">opsional</span><input name="promo_text" maxlength="300" value="{{ old('promo_text', $draft['promo_text']) }}"></label>
    </div>
    <h3>Testimoni (maksimal 6)</h3>
    @for($i = 0; $i < 6; $i++)@php $t = $draft['testimonials'][$i] ?? ['name' => '', 'text' => '']; @endphp
        <div class="form-grid"><label>Nama<input name="testimonials[{{ $i }}][name]" maxlength="60" value="{{ $t['name'] }}"></label><label>Testimoni<input name="testimonials[{{ $i }}][text]" maxlength="240" value="{{ $t['text'] }}"></label></div>
    @endfor
    <h3>Pertanyaan umum (maksimal 8)</h3>
    @for($i = 0; $i < 8; $i++)@php $f = $draft['faq'][$i] ?? ['q' => '', 'a' => '']; @endphp
        <div class="form-grid"><label>Pertanyaan<input name="faq[{{ $i }}][q]" maxlength="120" value="{{ $f['q'] }}"></label><label>Jawaban<input name="faq[{{ $i }}][a]" maxlength="400" value="{{ $f['a'] }}"></label></div>
    @endfor
    <h3>Media sosial</h3>
    <div class="form-grid">@foreach(\App\Support\SiteBuilder::SOCIALS as $key => $label)<label>{{ $label }} <span class="optional">nama akun</span><input name="social[{{ $key }}]" maxlength="60" value="{{ $draft['social'][$key] ?? '' }}"></label>@endforeach</div>
    <h3>Gambar</h3>
    <div class="form-grid">
        <label>Logo <span class="optional">JPG/PNG/WebP, maks 2 MB</span><input type="file" name="logo" accept="image/*">@if($draft['logo_path'])<span class="optional"><input type="checkbox" name="remove_logo" value="1"> Hapus logo</span>@endif</label>
        <label>Foto sampul <span class="optional">maks 4 MB</span><input type="file" name="cover" accept="image/*">@if($draft['cover_path'])<span class="optional"><input type="checkbox" name="remove_cover" value="1"> Hapus sampul</span>@endif</label>
    </div>
    <h3>Galeri foto <span class="optional">maksimal {{ \App\Support\SiteBuilder::MAX_GALLERY }} foto, aktifkan blok "Galeri foto" di atas</span></h3>
    @foreach(($draft['gallery'] ?? []) as $i => $photo)<label style="display:inline-block;margin-right:8px"><span class="optional">Foto {{ $i + 1 }}</span><br><input type="checkbox" name="remove_gallery[]" value="{{ $i }}"> Hapus</label>@endforeach
    <label>Tambah foto<input type="file" name="gallery_files[]" accept="image/*" multiple></label>
    <h3>CSS tambahan <span class="optional">paket Pro</span></h3>
    @if($isPro)<label>Gaya tambahan<textarea name="custom_css" rows="6" maxlength="4000" placeholder=".block h2 { letter-spacing: .5px; }">{{ old('custom_css', $draft['custom_css'] ?? '') }}</textarea></label>
    <p class="optional">Tanpa gambar atau font luar, tanpa skrip, tanpa position fixed. Form pesanan, tautan laporan, dan lencana tidak bisa diubah. Tampil setelah diterbitkan.</p>
    @else<p class="optional">CSS tambahan tersedia di paket Pro.</p>@endif
    <p class="optional">Gambar baru tampil di halaman publik setelah diterbitkan. Slogan, jam buka, alamat, dan WhatsApp diatur di menu Toko online.</p>
    <div class="form-actions"><button class="btn btn-primary">Simpan draf</button></div></div>
</form>

<div class="card form-card" style="margin-bottom:20px"><h2>Skor SEO: {{ $seo['score'] }}/100</h2>
    <ul>@foreach($seo['items'] as $item)<li>{{ $item['ok'] ? '✓' : '✗' }} {{ $item['text'] }}</li>@endforeach</ul>
    <p class="optional">Sitemap: {{ $publicUrl }}/sitemap.xml. Halaman tambahan dan blog ada di <a href="{{ route('site.pages') }}">Halaman &amp; blog</a>. Panduan Google dan saran teks dari AI ada di <a href="{{ route('site.services') }}">Layanan SEO &amp; domain</a>.</p></div>

<div class="card form-card" style="margin-bottom:20px"><h2>Statistik 30 hari terakhir</h2>
    <p>Kunjungan: <b>{{ number_format($stats['visits']) }}</b> · Klik WhatsApp: <b>{{ number_format($stats['wa_clicks']) }}</b></p>
    @if($isPro)
        @if($stats['sources'])<p>Sumber: @foreach($stats['sources'] as $source => $total){{ $source }} {{ $total }}@if(! $loop->last), @endif @endforeach</p>@endif
        @if($stats['top_products'])<p>Produk paling dilihat: @foreach($stats['top_products'] as $row){{ $row['name'] }} ({{ $row['views'] }})@if(! $loop->last), @endif @endforeach</p>@endif
    @else<p class="optional">Sumber kunjungan dan produk terlaris tersedia di paket Pro.</p>@endif</div>

<div class="card form-card"><h2>Domain</h2>
    @if($subdomainUrl)<p>Alamat gratis: <b>{{ $subdomainUrl }}</b></p>@endif
    @if(! $isPro)<p class="optional">Domain sendiri (mis. tokoanda.com), statistik lengkap, dan tanpa tulisan "Dibuat dengan R Kasir" tersedia di paket Pro.</p>
    @else
    <form method="post" action="{{ route('site.domains.store') }}" style="display:flex;gap:8px;flex-wrap:wrap">@csrf<input name="domain" placeholder="tokoanda.com" required maxlength="190"><button class="btn btn-primary">Tambah domain</button></form>
    @foreach($domains as $d)
        <div class="card" style="margin-top:12px;padding:12px"><b>{{ $d->domain }}</b> — {{ ['pending' => 'Menunggu verifikasi', 'verified' => 'Terverifikasi, belum diarahkan', 'active' => 'Aktif'][$d->status] ?? $d->status }}
            @if($d->status !== 'active')
                <ol><li>Tambahkan catatan TXT: nama <code>{{ $verifyPrefix }}{{ $d->domain }}</code>, nilai <code>{{ $d->verify_token }}</code>.</li>
                    <li>Arahkan domain: CNAME ke <code>{{ $domainTarget ?: '(belum diatur admin)' }}</code>@if($domainIps) atau A record ke <code>{{ implode(', ', $domainIps) }}</code>@endif.</li></ol>
            @endif
            @if($d->last_check_message)<div class="optional">{{ $d->last_check_message }}</div>@endif
            <form method="post" action="{{ route('site.domains.check', $d->id) }}" style="display:inline">@csrf<button class="btn btn-secondary">Periksa</button></form>
            <form method="post" action="{{ route('site.domains.destroy', $d->id) }}" style="display:inline" onsubmit="return confirm('Hapus domain ini?')">@csrf @method('DELETE')<button class="btn btn-secondary">Hapus</button></form></div>
    @endforeach
    @endif</div>
@endsection
