<!doctype html>
<html lang="id">
<head>
    @include('catalog._head', ['title' => 'Pesanan '.$order->number.' · '.$tenant->name, 'description' => 'Status pesanan '.$order->number, 'canonical' => $links['home'].'/pesanan/'.$token, 'ogType' => 'website', 'preview' => true])
</head>
<body>
<div class="wrap"><div class="detail">
    <a href="{{ $links['home'] }}">&larr; {{ $tenant->name }}</a>
    <h1>Pesanan {{ $order->number }}</h1>
    <p><span class="badge {{ $order->status === 'cancelled' ? 'no' : 'ok' }}">{{ $statuses[$order->status] ?? $order->status }}</span>@if($order->paid_at) <span class="badge ok">Sudah dibayar</span>@endif</p>
    <ul>@foreach($items as $i)<li>{{ $i->quantity }} x {{ $i->name }} — Rp {{ number_format($i->line_total, 0, ',', '.') }}</li>@endforeach</ul>
    <p><b>Total Rp {{ number_format($order->total, 0, ',', '.') }}</b></p>
    @if($canPay)
        <button class="btn" type="button" id="pay-btn">Bayar Rp {{ number_format($order->total, 0, ',', '.') }} dengan QRIS</button>
        <div id="qr" style="text-align:center;margin-top:14px"></div><p id="msg" style="text-align:center"></p>
    @elseif(! $order->paid_at && $order->status !== 'cancelled')<p>Pembayaran dilakukan langsung ke toko.</p>@endif
    @if($settings['whatsapp'])<p><a class="btn ghost" href="https://wa.me/{{ $settings['whatsapp'] }}?text={{ rawurlencode('Halo '.$tenant->name.', saya mau tanya pesanan '.$order->number) }}" rel="noopener">Tanya toko via WhatsApp</a></p>@endif
    <small>Simpan tautan halaman ini untuk melihat status pesanan.</small>
</div></div>
@if($canPay)
<script src="https://cdn.jsdelivr.net/npm/qrcode@1.5.4/build/qrcode.min.js"></script>
<script>
(function () {
    var btn = document.getElementById('pay-btn'), msg = document.getElementById('msg'), box = document.getElementById('qr'), timer = null;
    function say(t) { msg.textContent = t; }
    function poll(url) {
        timer = setInterval(function () {
            fetch(url, {headers: {'Accept': 'application/json'}}).then(function (r) { return r.json(); }).then(function (d) {
                if (d.status === 'paid') { clearInterval(timer); say('Pembayaran diterima. Terima kasih!'); setTimeout(function () { location.reload(); }, 1500); }
                else if (d.status === 'expired' || d.status === 'cancelled' || d.status === 'needs_review' || d.status === 'amount_mismatch') { clearInterval(timer); box.innerHTML = ''; btn.disabled = false; say(d.status === 'expired' ? 'QRIS kedaluwarsa. Buat ulang.' : 'Pembayaran sedang diperiksa toko.'); }
            }).catch(function () {});
        }, 4000);
    }
    btn.addEventListener('click', function () {
        btn.disabled = true; say('Membuat QRIS…');
        fetch(@json($qrisUrl), {method: 'POST', headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': @json(csrf_token())}, body: '{}'})
            .then(function (r) { return r.json().then(function (d) { return {ok: r.ok, d: d}; }); })
            .then(function (res) {
                if (!res.ok) { btn.disabled = false; say(res.d.message || 'Gagal membuat QRIS.'); return; }
                var canvas = document.createElement('canvas'); box.innerHTML = ''; box.appendChild(canvas);
                if (window.QRCode) { QRCode.toCanvas(canvas, res.d.qr_string, {width: 240}); } else { box.textContent = res.d.qr_string; }
                say('Pindai QRIS ini dan selesaikan pembayaran.'); poll(res.d.status_url);
            }).catch(function () { btn.disabled = false; say('Koneksi bermasalah. Coba lagi.'); });
    });
})();
</script>
@endif
</body>
</html>
