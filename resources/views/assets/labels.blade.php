@extends('layouts.app')
@section('title','Label QR aset')
@section('crumb','Label QR aset')
@section('content')
<style>
.label-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:10px}
.asset-label{border:1px dashed #9ca3af;border-radius:8px;padding:10px;text-align:center;break-inside:avoid}
.asset-label canvas{width:110px!important;height:110px!important}
.asset-label b{display:block;font-size:13px}
.asset-label small{display:block;color:#6b7280}
@media print{.page-heading,.sidebar,.topbar,nav,.no-print{display:none!important}.label-grid{gap:6px}}
</style>
<div class="page-heading no-print"><div><div class="eyebrow">ASET USAHA</div><h1>Label QR aset</h1><p>Cetak lalu tempel di aset. Saat opname, pindai QR dengan kamera HP.</p></div>
    <div class="page-actions"><a class="btn btn-secondary" href="{{ route('assets.index') }}">← Aset usaha</a><button class="btn btn-primary" type="button" onclick="window.print()">Cetak</button></div></div>
<div class="label-grid">
@forelse($assets as $asset)
    <div class="asset-label"><canvas data-qr="{{ route('assets.show', $asset->id) }}" aria-label="QR {{ $asset->code }}"></canvas><b>{{ $asset->code }}</b><span>{{ $asset->name }}</span>@if($asset->location)<small>{{ $asset->location }}</small>@endif<small>{{ $tenantName }}</small></div>
@empty<p class="muted">Belum ada aset.</p>@endforelse
</div>
<script src="https://cdn.jsdelivr.net/npm/qrcode@1.5.4/build/qrcode.min.js"></script>
<script>
document.querySelectorAll('canvas[data-qr]').forEach(function (canvas) {
    if (window.QRCode) { QRCode.toCanvas(canvas, canvas.dataset.qr, {width: 220, margin: 1}, function () {}); }
});
</script>
@endsection
