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
            @if($p->has_image)<a href="{{ $links['productLocal']($p->id) }}"><img src="{{ $links['photo']($p->id) }}" alt="{{ $p->name }}" loading="lazy" style="width:100%;aspect-ratio:1;object-fit:cover;border-radius:10px;margin-bottom:8px"></a>@endif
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
    @if(! empty($nav))<div class="foot" style="margin-top:12px">@foreach($nav as $n)<a href="{{ $links['home'] }}{{ $n['path'] }}">{{ $n['label'] }}</a>@if(! $loop->last) · @endif @endforeach</div>@endif
    @unless($preview)
    <details class="foot" style="margin-top:12px"><summary>Laporkan halaman ini</summary>
        @if(request('dilapor') === '1')
            <p>Terima kasih, laporan Anda sudah kami terima.</p>
        @elseif(request('dilapor') === 'gagal')
            <p>Laporan belum terkirim, periksa isian Anda.</p>
        @else
        <form method="post" action="{{ $links['home'] }}/lapor">@csrf
            <select name="reason" required>@foreach(\App\Http\Controllers\PublicCatalogController::REPORT_REASONS as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
            <input name="detail" maxlength="500" placeholder="Jelaskan singkat (opsional)"> <input name="contact" maxlength="120" placeholder="Kontak Anda (opsional)">
            <input name="website" tabindex="-1" autocomplete="off" style="position:absolute;left:-9999px" aria-hidden="true">
            <button class="btn ghost" type="submit">Kirim laporan</button>
        </form>
        @endif
    </details>
    @endunless
    <div class="foot">Harga dan ketersediaan dapat berubah. Pesanan dikonfirmasi lewat WhatsApp.</div>
    @if($badge)<div class="madeby">Dibuat dengan R Kasir</div>@endif
</div>
<div class="bar" id="basket-bar"><div><b id="basket-count">0</b> barang · perkiraan <b id="basket-total">Rp 0</b></div><div><button class="btn ghost" type="button" id="basket-clear">Kosongkan</button> <a class="btn ghost" id="basket-order" href="#" rel="noopener" data-wa>Pesan via WhatsApp</a>@unless($preview) <button class="btn" type="button" id="basket-send">Kirim pesanan</button>@endunless</div></div>
@unless($preview)
<div id="order-box" hidden style="position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:50;display:none;align-items:center;justify-content:center;padding:16px">
    <form id="order-form" style="background:#fff;color:#111;border-radius:14px;padding:18px;max-width:380px;width:100%;display:grid;gap:8px">
        <b>Kirim pesanan ke {{ $tenant->name }}</b>
        <input name="name" placeholder="Nama Anda" required maxlength="120" autocomplete="name">
        <input name="phone" placeholder="Nomor WhatsApp, mis. 0812..." required maxlength="24" autocomplete="tel" inputmode="tel">
        <input name="note" placeholder="Catatan (alamat, jam ambil, dll)" maxlength="300">
        <input name="website" tabindex="-1" autocomplete="off" style="position:absolute;left:-9999px" aria-hidden="true">
        <div id="order-msg" style="font-size:13px"></div>
        <div style="display:flex;gap:8px"><button class="btn" type="submit" id="order-submit">Kirim</button><button class="btn ghost" type="button" id="order-cancel">Tutup</button></div>
        <small>Toko akan mengonfirmasi lewat WhatsApp. Harga final dihitung toko.</small></form></div>
@endunless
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
    var send = document.getElementById('basket-send'), box = document.getElementById('order-box');
    if (send && box) {
        var form = document.getElementById('order-form'), msg = document.getElementById('order-msg');
        send.addEventListener('click', function () { box.style.display = 'flex'; box.hidden = false; });
        document.getElementById('order-cancel').addEventListener('click', function () { box.style.display = 'none'; });
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var items = Object.keys(basket).map(function (id) { return { id: id, qty: basket[id].qty }; });
            var btn = document.getElementById('order-submit'); btn.disabled = true; msg.textContent = 'Mengirim...';
            fetch(@json($links['home'].'/pesan', JSON_UNESCAPED_SLASHES), { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': @json(csrf_token()) },
                body: JSON.stringify({ name: form.name.value, phone: form.phone.value, note: form.note.value, website: form.website.value, items: items }) })
                .then(function (r) { return r.json().then(function (j) { return { ok: r.ok && j.ok, j: j }; }); })
                .then(function (r) {
                    btn.disabled = false;
                    if (!r.ok) { msg.textContent = r.j.message || 'Pesanan belum terkirim, coba lagi.'; return; }
                    basket = {}; save();
                    msg.innerHTML = 'Pesanan <b>' + r.j.number + '</b> terkirim.' + (r.j.track_url ? ' <a href="' + r.j.track_url + '">Lihat atau bayar pesanan</a>' : '') + (r.j.whatsapp ? ' · <a href="' + r.j.whatsapp + '" rel="noopener">Kabari lewat WhatsApp</a>' : '');
                    form.querySelectorAll('input').forEach(function (i) { if (i.name !== 'website') i.disabled = true; }); btn.hidden = true;
                })
                .catch(function () { btn.disabled = false; msg.textContent = 'Koneksi bermasalah, coba lagi.'; });
        });
    }
    render();
})();
</script>
</body>
</html>
