@extends('layouts.app')
@section('title',$stocktake->title)
@section('crumb','Opname aset')
@section('content')
@php $open = $stocktake->status === 'open'; $remaining = $items->whereNull('found')->count(); @endphp
<div class="page-heading"><div><div class="eyebrow">OPNAME ASET</div><h1>{{ $stocktake->title }}</h1><p>{{ $open ? 'Pindai QR di setiap aset atau ketik kodenya. Belum dipindai: '.$remaining.'.' : 'Selesai '.\Illuminate\Support\Carbon::parse($stocktake->completed_at)->format('d M Y H:i').'.' }}</p></div>
    <div class="page-actions"><a class="btn btn-secondary" href="{{ route('assets.stocktakes.index') }}">← Daftar opname</a></div></div>
@if($open)
<div class="card section-card">
    <video id="scan-video" playsinline muted style="width:100%;max-width:360px;display:none;border-radius:8px"></video>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:end;margin-top:8px">
        <button type="button" class="btn btn-secondary" id="scan-camera" style="display:none">Buka kamera</button>
        <label>Kode aset<input id="scan-code" autocomplete="off" placeholder="AST-0001" maxlength="300"></label>
        <label>Kondisi<select id="scan-condition">@foreach($conditions as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
        <button type="button" class="btn btn-primary" id="scan-send">Tandai ditemukan</button>
    </div>
    <p id="scan-msg" class="muted" role="status" aria-live="polite"></p>
</div>
@endif
<div class="card section-card"><div class="table-wrap"><table class="table"><thead><tr><th>Aset</th><th>Lokasi tercatat</th><th>Hasil</th>@if($open)<th></th>@endif</tr></thead><tbody>
@foreach($items as $item)
<tr id="item-{{ $item->business_asset_id }}"><td class="td-main">{{ $item->asset_name }}<span class="td-sub">{{ $item->asset_code }}</span></td><td>{{ $item->expected_location ?: '—' }}</td>
<td>@if($item->found === null)Belum diperiksa@elseif($item->found)Ditemukan · {{ $conditions[$item->condition] ?? 'Baik' }}@else<b>Tidak ditemukan</b>@endif{{ $item->note ? ' · '.$item->note : '' }}</td>
@if($open)<td><form method="post" action="{{ route('assets.stocktakes.item', [$stocktake->id, $item->id]) }}" style="display:flex;gap:6px;flex-wrap:wrap">@csrf<input name="note" maxlength="255" placeholder="Catatan" value="{{ $item->note }}" style="max-width:140px"><button name="found" value="1" class="btn btn-secondary">Ada</button><button name="found" value="0" class="btn btn-secondary">Tidak ada</button></form></td>@endif</tr>
@endforeach
</tbody></table></div></div>
@if($open)
<form method="post" action="{{ route('assets.stocktakes.complete', $stocktake->id) }}" onsubmit="return confirm('Selesaikan opname? Aset yang belum dipindai ditandai tidak ditemukan.')">@csrf<button class="btn btn-primary">Selesaikan opname</button></form>
<script>
(function () {
    var url = @json(route('assets.stocktakes.scan', $stocktake->id)), token = @json(csrf_token());
    var msg = document.getElementById('scan-msg'), input = document.getElementById('scan-code'), cond = document.getElementById('scan-condition');
    var busy = false, last = '', lastAt = 0;
    function send(code) {
        if (busy || !code) { return; }
        busy = true;
        fetch(url, {method: 'POST', headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token}, body: JSON.stringify({code: code, condition: cond.value})})
            .then(function (r) { return r.json().then(function (d) { return {ok: r.ok, d: d}; }); })
            .then(function (res) { msg.textContent = res.d.message || 'Gagal.'; msg.className = res.ok ? 'ok' : 'err'; if (res.ok && !res.d.already) { setTimeout(function () { location.reload(); }, 900); } input.value = ''; })
            .catch(function () { msg.textContent = 'Gagal terhubung. Coba lagi.'; msg.className = 'err'; })
            .finally(function () { busy = false; });
    }
    document.getElementById('scan-send').addEventListener('click', function () { send(input.value.trim()); });
    input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); send(input.value.trim()); } });
    if ('BarcodeDetector' in window && navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
        var button = document.getElementById('scan-camera'), video = document.getElementById('scan-video');
        button.style.display = '';
        button.addEventListener('click', function () {
            navigator.mediaDevices.getUserMedia({video: {facingMode: 'environment'}}).then(function (stream) {
                video.srcObject = stream; video.style.display = ''; video.play(); button.style.display = 'none';
                var detector = new BarcodeDetector({formats: ['qr_code']});
                (function loop() {
                    detector.detect(video).then(function (codes) {
                        if (codes.length && (codes[0].rawValue !== last || Date.now() - lastAt > 4000)) { last = codes[0].rawValue; lastAt = Date.now(); send(last); }
                    }).catch(function () {}).finally(function () { requestAnimationFrame(loop); });
                })();
            }).catch(function () { msg.textContent = 'Kamera tidak bisa dibuka. Ketik kode aset saja.'; msg.className = 'err'; });
        });
    }
})();
</script>
@endif
@endsection
