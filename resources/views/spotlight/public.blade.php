<!doctype html>
<html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Toko Pilihan R Kasir</title>
<meta name="description" content="Toko UMKM pilihan yang tumbuh dan konsisten bersama R Kasir."><link rel="stylesheet" href="{{ asset('css/catalog.css') }}"></head>
<body><div class="wrap"><header class="hero"><h1>★ Toko Pilihan R Kasir</h1><p>Toko UMKM yang tumbuh dan konsisten, ditampilkan atas izin pemiliknya.</p></header>
@forelse($entries as $e)
    <article class="card" style="margin-bottom:12px"><span class="cat">{{ $e->theme }}</span><h3>{{ $e->name }}</h3><div style="white-space:pre-line">{{ $e->caption }}</div>
        @if($e->has_catalog)<p><a class="btn" href="{{ route('catalog.public', $e->slug) }}" rel="noopener">Kunjungi toko</a></p>@endif</article>
@empty<div class="empty">Belum ada toko pilihan.</div>@endforelse
<div class="foot">Penilaian berdasarkan pertumbuhan, konsistensi, dan kerapian data. Keputusan akhir ada pada tim R Tech.</div></div></body></html>
