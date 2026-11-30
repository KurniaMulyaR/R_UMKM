<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    @php $metaDescription = $settings['tagline'] ?: ($settings['about'] ? \Illuminate\Support\Str::limit($settings['about'], 150) : 'Katalog produk '.$tenant->name); @endphp
    <title>{{ $tenant->name }}</title>
    <meta name="description" content="{{ $metaDescription }}">
    <link rel="canonical" href="{{ route('catalog.public', $tenant->slug) }}">
    <meta property="og:title" content="{{ $tenant->name }}"><meta property="og:description" content="{{ $metaDescription }}"><meta property="og:type" content="website"><meta property="og:url" content="{{ route('catalog.public', $tenant->slug) }}">
    <link rel="stylesheet" href="{{ asset('css/catalog.css') }}">
</head>
<body>
<div class="wrap">
    <header class="hero"><h1>{{ $tenant->name }}</h1>@if($settings['tagline'])<p>{{ $settings['tagline'] }}</p>@endif</header>
    @if($settings['about'])<p style="max-width:720px">{{ $settings['about'] }}</p>@endif
    <div class="info">
        @if($settings['address'])<div><small>Alamat</small>{{ $settings['address'] }}</div>@endif
        @if($settings['hours'])<div><small>Jam buka</small>{{ $settings['hours'] }}</div>@endif
        <div><small>Pesan lewat WhatsApp</small><a href="https://wa.me/{{ $settings['whatsapp'] }}">+{{ $settings['whatsapp'] }}</a></div>
    </div>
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
            <h3><a href="{{ route('catalog.product', [$tenant->slug, $p->id]) }}">{{ $p->name }}</a></h3>
            <div class="price">{{ $p->has_price_range ? 'Mulai ' : '' }}Rp {{ number_format($p->price, 0, ',', '.') }}@if($p->unit_symbol) <small style="font-weight:400;color:var(--muted)">/ {{ $p->unit_symbol }}</small>@endif</div>
            <span class="badge {{ $p->available ? 'ok' : 'no' }}">{{ $p->available ? 'Tersedia' : 'Habis' }}</span>
            <button class="btn" type="button" data-add data-id="{{ $p->id }}" data-name="{{ $p->name }}" data-price="{{ $p->price }}" @disabled(! $p->available)>Tambah</button>
        </article>
        @endforeach
    </div>
    @endif
    <div class="foot">Harga dan ketersediaan dapat berubah. Pesanan dikonfirmasi lewat WhatsApp.</div>
</div>
<div class="bar" id="basket-bar"><div><b id="basket-count">0</b> barang · perkiraan <b id="basket-total">Rp 0</b></div><div><button class="btn ghost" type="button" id="basket-clear">Kosongkan</button> <a class="btn" id="basket-order" href="#" rel="noopener">Pesan via WhatsApp</a></div></div>
<script>
(function () {
    var key = 'rk_basket_{{ $tenant->slug }}', shop = @json($tenant->name), phone = @json($settings['whatsapp']), basket = {};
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
    render();
})();
</script>
</body>
</html>
