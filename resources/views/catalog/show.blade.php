<!doctype html>
<html lang="id">
<head>
    @php $metaDescription = $settings['tagline'] ?: ($settings['about'] ? \Illuminate\Support\Str::limit($settings['about'], 150) : 'Katalog produk '.$tenant->name); @endphp
    @include('catalog._head', ['title' => $tenant->name, 'description' => $metaDescription, 'canonical' => $links['canonical'], 'ogType' => 'website'])
</head>
<body>
@if($preview)<div style="background:#b45309;color:#fff;text-align:center;padding:6px;font-size:13px">Pratinjau draf — belum terlihat oleh pengunjung</div>@endif
@if($site['cover_path'])<div class="cover" style="background-image:url('{{ $links['asset']('cover') }}')"></div>@endif
<div class="wrap">
@foreach($site['blocks'] as $block)
@continue(! $block['visible'])
@switch($block['type'])
@case('hero')
    <header class="hero">@if($site['logo_path'])<img class="logo" src="{{ $links['asset']('logo') }}" alt="Logo {{ $tenant->name }}">@endif<h1>{{ $tenant->name }}</h1>@if($spotlight)<p><a href="{{ route('spotlight.public') }}" rel="noopener" style="font-weight:600">★ Toko Pilihan R Kasir</a></p>@endif @if($settings['tagline'])<p>{{ $settings['tagline'] }}</p>@endif</header>
    @if($settings['about'])<p style="max-width:720px">{{ $settings['about'] }}</p>@endif
    @break
@case('hours')
    <div class="info">
        @if($settings['address'])<div><small>Alamat</small>{{ $settings['address'] }}@if($settings['address'])<br><a href="https://www.google.com/maps/search/?api=1&query={{ rawurlencode($settings['address']) }}" rel="noopener" target="_blank">Lihat peta</a>@endif</div>@endif
        @if($settings['hours'])<div><small>Jam buka</small>{{ $settings['hours'] }}</div>@endif
        <div><small>Pesan lewat WhatsApp</small><a href="https://wa.me/{{ $settings['whatsapp'] }}" data-wa>+{{ $settings['whatsapp'] }}</a></div>
    </div>
    @break
@case('whatsapp')
    <div class="block"><a class="btn" data-wa href="https://wa.me/{{ $settings['whatsapp'] }}?text={{ rawurlencode('Halo '.$tenant->name.', saya mau tanya.') }}" rel="noopener">Pesan via WhatsApp</a></div>
    @break
@case('promo')
    @if($site['promo_title'] !== '' || $site['promo_text'] !== '')<div class="block quote"><h2>{{ $site['promo_title'] ?: 'Promo' }}</h2><p style="margin:0">{{ $site['promo_text'] }}</p></div>@endif
    @break
@case('testimonials')
    @if($site['testimonials'])<div class="block"><h2>Kata pelanggan</h2>@foreach($site['testimonials'] as $t)<div class="quote">“{{ $t['text'] }}”<br><small class="cat">{{ $t['name'] }}</small></div>@endforeach</div>@endif
    @break
@case('faq')
    @if($site['faq'])<div class="block"><h2>Pertanyaan umum</h2>@foreach($site['faq'] as $f)<details class="quote"><summary><b>{{ $f['q'] }}</b></summary><p style="margin:8px 0 0">{{ $f['a'] }}</p></details>@endforeach</div>@endif
    @break
@case('gallery')
    @if(! empty($site['gallery']))<div class="block"><h2>Galeri</h2><div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px">@foreach($site['gallery'] as $i => $photo)<img src="{{ $links['asset']('galeri-'.($i + 1)) }}" alt="Foto {{ $tenant->name }} {{ $i + 1 }}" loading="lazy" style="width:100%;aspect-ratio:1;object-fit:cover;border-radius:10px">@endforeach</div></div>@endif
    @break
@case('social')
    @if($site['social'])<div class="block"><h2>Ikuti kami</h2>@foreach($site['social'] as $network => $handle)<a class="btn ghost" rel="noopener nofollow" target="_blank" href="{{ \App\Support\SiteBuilder::socialUrl($network, $handle) }}">{{ \App\Support\SiteBuilder::SOCIALS[$network] ?? $network }}</a> @endforeach</div>@endif
    @break
@case('catalog')
    <form class="filters" method="get">
        <input name="q" value="{{ $search }}" placeholder="Cari produk" aria-label="Cari produk">
        @if($categories->isNotEmpty())<select name="kategori" aria-label="Kategori"><option value="">Semua kategori</option>@foreach($categories as $c)<option value="{{ $c->id }}" @selected($categoryId === $c->id)>{{ $c->name }}</option>@endforeach</select>@endif
        <button class="btn ghost">Cari</button>
    </form>
    @if($products->isEmpty())<div class="empty">Belum ada produk yang cocok.</div>
    @else
    <div class="grid">
        @foreach($products as $p)
        <article class="card">
            @if($p->category_name)<span class="cat">{{ $p->category_name }}</span>@endif
            <h3><a href="{{ $links['productLocal']($p->id) }}">{{ $p->name }}</a></h3>
            <div class="price">{{ $p->has_price_range ? 'Mulai ' : '' }}Rp {{ number_format($p->price, 0, ',', '.') }}@if($p->unit_symbol) <small style="font-weight:400;color:var(--muted)">/ {{ $p->unit_symbol }}</small>@endif</div>
            <span class="badge {{ $p->available ? 'ok' : 'no' }}">{{ $p->available ? 'Tersedia' : 'Habis' }}</span>
            <button class="btn" type="button" data-add data-id="{{ $p->id }}" data-name="{{ $p->name }}" data-price="{{ $p->price }}" @disabled(! $p->available)>Tambah</button>
        </article>
        @endforeach
    </div>
    @endif
    @break
@endswitch
@endforeach
    @unless($preview)
    <details class="foot" style="margin-top:12px"><summary>Laporkan halaman ini</summary>
        @if(request('dilapor') === '1')<p>Terima kasih, laporan Anda sudah kami terima.</p>@else@if(request('dilapor') === 'gagal')<p>Laporan belum terkirim, periksa isian Anda.</p>@endif
        <form method="post" action="{{ $links['home'] }}/lapor">@csrf
            <select name="reason" required>@foreach(\App\Http\Controllers\PublicCatalogController::REPORT_REASONS as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
            <input name="detail" maxlength="500" placeholder="Jelaskan singkat (opsional)"> <input name="contact" maxlength="120" placeholder="Kontak Anda (opsional)">
            <input name="website" tabindex="-1" autocomplete="off" style="position:absolute;left:-9999px" aria-hidden="true">
            <button class="btn ghost" type="submit">Kirim laporan</button></form>@endif</details>
    @endunless
    <div class="foot">Harga dan ketersediaan dapat berubah. Pesanan dikonfirmasi lewat WhatsApp.</div>
    @if($badge)<div class="madeby">Dibuat dengan R Kasir</div>@endif
</div>
<div class="bar" id="basket-bar"><div><b id="basket-count">0</b> barang · perkiraan <b id="basket-total">Rp 0</b></div><div><button class="btn ghost" type="button" id="basket-clear">Kosongkan</button> <a class="btn" id="basket-order" href="#" rel="noopener" data-wa>Pesan via WhatsApp</a></div></div>
<script>
(function () {
    var key = 'rk_basket_{{ $tenant->slug }}', shop = @json($tenant->name), phone = @json($settings['whatsapp']), basket = {}, clickUrl = @json($preview ? null : $links['click']);
    try { basket = JSON.parse(localStorage.getItem(key) || '{}') || {}; } catch (e) { basket = {}; }
    var rp = function (n) { return 'Rp ' + Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.'); };
    var bar = document.getElementById('basket-bar'), order = document.getElementById('basket-order');
    function save() { try { localStorage.setItem(key, JSON.stringify(basket)); } catch (e) {} render(); }
    function render() {
        var ids = Object.keys(basket), count = 0, total = 0, lines = [];
        ids.forEach(function (id) { var i = basket[id]; count += i.qty; total += i.qty * i.price; lines.push('- ' + i.qty + ' x ' + i.name + ' (' + rp(i.price) + ')'); });
        document.getElementById('basket-count').textContent = count;
        document.getElementById('basket-total').textContent = rp(total);
        bar.classList.toggle('show', count > 0);
        var text = 'Halo ' + shop + ', saya mau pesan:\n' + lines.join('\n') + '\nPerkiraan total: ' + rp(total);
        order.href = 'https://wa.me/' + phone + '?text=' + encodeURIComponent(text);
    }
    document.querySelectorAll('[data-add]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var id = btn.dataset.id, cur = basket[id] || { name: btn.dataset.name, price: Number(btn.dataset.price), qty: 0 };
            cur.qty += 1; basket[id] = cur; save();
        });
    });
    document.getElementById('basket-clear').addEventListener('click', function () { basket = {}; save(); });
    document.querySelectorAll('[data-wa]').forEach(function (a) { a.addEventListener('click', function () {
        if (clickUrl && navigator.sendBeacon) { var f = new FormData(); navigator.sendBeacon(clickUrl, f); } }); });
    render();
})();
</script>
</body>
</html>
