<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">
    <title>Tagihan {{ $sale->sale_number }} · {{ $tenant->name }}</title>
    <style>
        body{margin:0;background:#f4f6f5;font:15px/1.5 system-ui,sans-serif;color:#1c2b25}
        .wrap{max-width:560px;margin:0 auto;padding:20px 14px 40px}
        .card{background:#fff;border-radius:14px;padding:18px;margin-bottom:14px;box-shadow:0 1px 3px rgba(0,0,0,.08)}
        h1{font-size:20px;margin:0 0 2px}.muted{color:#66756e;font-size:13px}
        table{width:100%;border-collapse:collapse}td,th{padding:6px 0;text-align:left;vertical-align:top}.r{text-align:right}
        .row{display:flex;justify-content:space-between;padding:4px 0}.due{font-size:24px;font-weight:700}
        button{background:#0f7a55;color:#fff;border:0;border-radius:10px;padding:12px 16px;font:600 15px system-ui;width:100%;cursor:pointer}
        button[disabled]{opacity:.6}.ok{color:#0f7a55;font-weight:700}.err{color:#b3261e}
        #qr{text-align:center;margin-top:14px}
    </style>
</head>
<body>
@php $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.'); @endphp
<div class="wrap">
    <div class="card">
        <h1>{{ $tenant->legal_name ?: $tenant->name }}</h1>
        <div class="muted">{{ $outlet->name }}@if($outlet->address) · {{ $outlet->address }}@endif</div>
        <div style="margin-top:12px"><b>{{ $sale->sale_number }}</b> · {{ \Illuminate\Support\Carbon::parse($sale->sold_at)->timezone($tenant->timezone)->format('d M Y') }}@if($customer)<br><span class="muted">Untuk {{ $customer->name }}</span>@endif</div>
    </div>
    <div class="card">
        <table>
            @foreach($items as $item)
                <tr><td>{{ $item->name_snapshot }}@if($item->variant_snapshot) <span class="muted">({{ $item->variant_snapshot }})</span>@endif<br><span class="muted">{{ rtrim(rtrim(number_format((float) $item->quantity, 4, ',', '.'), '0'), ',') }} × {{ $rp($item->unit_price) }}</span></td><td class="r">{{ $rp($item->line_total) }}</td></tr>
            @endforeach
        </table>
        <hr style="border:0;border-top:1px solid #e3e9e6">
        <div class="row"><span>Total</span><b>{{ $rp($sale->grand_total) }}</b></div>
        @if((float) $sale->returned_total > 0)<div class="row"><span>Retur</span><b>- {{ $rp($sale->returned_total) }}</b></div>@endif
        <div class="row"><span>Sudah dibayar</span><b>{{ $rp($sale->paid_total) }}</b></div>
        <div class="row"><span>Sisa tagihan</span><span class="due" id="balance">{{ $rp($balance) }}</span></div>
    </div>
    @if($payments->isNotEmpty())
        <div class="card"><b>Riwayat pembayaran</b><table>@foreach($payments as $payment)<tr><td class="muted">{{ \Illuminate\Support\Carbon::parse($payment->received_at)->timezone($tenant->timezone)->format('d M Y H:i') }}</td><td class="r">{{ $rp($payment->amount) }}</td></tr>@endforeach</table></div>
    @endif
    <div class="card" id="pay-card">
        @if($balance < 1)
            <div class="ok">Tagihan ini sudah lunas. Terima kasih!</div>
        @elseif($canPay)
            <b>Bayar sisa tagihan</b>
            <p class="muted">Bayar lewat QRIS dari aplikasi bank atau dompet digital mana pun.</p>
            <button id="pay-btn" type="button">Bayar {{ $rp($balance) }} dengan QRIS</button>
            <div id="qr"></div><p id="msg" class="muted" style="text-align:center"></p>
        @else
            <div class="muted">Pembayaran online belum tersedia. Hubungi {{ $tenant->name }} untuk melunasi tagihan.</div>
        @endif
    </div>
</div>
@if($canPay)
<script src="https://cdn.jsdelivr.net/npm/qrcode@1.5.4/build/qrcode.min.js"></script>
<script>
(function () {
    var btn = document.getElementById('pay-btn'), msg = document.getElementById('msg'), box = document.getElementById('qr'), timer = null;
    function say(text, cls) { msg.textContent = text; msg.className = cls || 'muted'; }
    function poll(url) {
        timer = setInterval(function () {
            fetch(url, {headers: {'Accept': 'application/json'}}).then(function (r) { return r.json(); }).then(function (d) {
                if (d.status === 'paid') { clearInterval(timer); say('Pembayaran diterima. Terima kasih!', 'ok'); setTimeout(function () { location.reload(); }, 1500); }
                else if (d.status === 'expired' || d.status === 'cancelled' || d.status === 'needs_review') { clearInterval(timer); box.innerHTML = ''; btn.disabled = false; say(d.status === 'needs_review' ? 'Pembayaran diterima, sedang diperiksa toko.' : 'QRIS kedaluwarsa. Buat ulang.', 'err'); }
            }).catch(function () {});
        }, 4000);
    }
    btn.addEventListener('click', function () {
        btn.disabled = true; say('Membuat QRIS…');
        fetch(@json(route('portal.charge', $token)), {method: 'POST', headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': @json(csrf_token())}, body: '{}'})
            .then(function (r) { return r.json().then(function (d) { return {ok: r.ok, d: d}; }); })
            .then(function (res) {
                if (!res.ok) { btn.disabled = false; say(res.d.message || 'Gagal membuat QRIS.', 'err'); return; }
                var canvas = document.createElement('canvas'); box.innerHTML = ''; box.appendChild(canvas);
                if (window.QRCode) { QRCode.toCanvas(canvas, res.d.qr_string, {width: 240}); } else { box.textContent = res.d.qr_string; }
                say('Pindai QRIS ini dan selesaikan pembayaran.'); poll(res.d.status_url);
            }).catch(function () { btn.disabled = false; say('Koneksi bermasalah. Coba lagi.', 'err'); });
    });
})();
</script>
@endif
</body>
</html>
