<!doctype html>
<html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Poster {{ $tenantName }}</title>
<style>
@page{size:1080px 1080px;margin:0}body{margin:0;background:#e5e7eb;font-family:system-ui,sans-serif}
.poster{width:1080px;height:1080px;margin:16px auto;background:linear-gradient(160deg,#0f7a55,#064e3b);color:#fff;display:flex;flex-direction:column;justify-content:space-between;padding:80px;box-sizing:border-box}
.tag{font-size:34px;letter-spacing:6px;text-transform:uppercase;opacity:.85}.name{font-size:92px;font-weight:800;line-height:1.05;margin:24px 0}.head{font-size:48px;font-weight:600}
.story,.growth{font-size:34px;line-height:1.35;opacity:.95}.growth{font-weight:700;background:rgba(255,255,255,.14);padding:20px 28px;border-radius:20px}.foot{font-size:30px;opacity:.85}
.bar{text-align:center;margin:8px}.bar button{font-size:16px;padding:10px 18px}@media print{body{background:#fff}.bar{display:none}.poster{margin:0}}
</style></head><body>
<div class="bar"><button onclick="window.print()">Cetak atau simpan sebagai PDF</button></div>
<div class="poster"><div><div class="tag">{{ $theme }}</div><div class="name">{{ $tenantName }}</div><div class="head">{{ $headline }}</div></div>
<div>@if($story)<p class="story">{{ $story }}</p>@endif @if($growth)<p class="growth">{{ $growth }}</p>@endif</div>
<div class="foot">Toko Pilihan R Kasir · #RKasir #UMKM #TokoPilihan</div></div></body></html>
