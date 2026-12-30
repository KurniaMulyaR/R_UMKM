<!doctype html>
<html lang="id">
<head>
    @php $metaDescription = $product->description ? \Illuminate\Support\Str::limit($product->description, 150) : $product->name.' di '.$tenant->name; @endphp
    @include('catalog._head', ['title' => $product->name.' · '.$tenant->name, 'description' => $metaDescription, 'canonical' => $productUrl, 'ogType' => 'product', 'preview' => false, 'ogImage' => $product->has_image ? $links['photo']($product->id) : null])
</head>
<body>
@php $orderText = 'Halo '.$tenant->name.', saya mau pesan '.$product->name.' (Rp '.number_format($product->price, 0, ',', '.').'). Apakah tersedia?'; @endphp
<div class="wrap"><div class="detail">
    <a href="{{ $links['home'] }}">&larr; {{ $tenant->name }}</a>
    @if($product->category_name)<div class="cat" style="margin-top:14px">{{ $product->category_name }}</div>@endif
    @if($product->has_image)<img src="{{ $links['photo']($product->id) }}" alt="{{ $product->name }}" style="width:100%;max-width:420px;border-radius:12px">@endif
    <h1>{{ $product->name }}</h1>
    <div class="price" style="font-size:24px">{{ $product->has_price_range ? 'Mulai ' : '' }}Rp {{ number_format($product->price, 0, ',', '.') }}@if($product->unit_symbol) <small style="font-weight:400;color:var(--muted)">/ {{ $product->unit_symbol }}</small>@endif</div>
    <p><span class="badge {{ $product->available ? 'ok' : 'no' }}">{{ $product->available ? 'Tersedia' : 'Habis' }}</span></p>
    @if($product->description)<p>{{ $product->description }}</p>@endif
    @if(! empty($simulation))
    <div style="margin:18px 0"><b>Simulasi cicilan syariah (estimasi)</b>
        <div style="font-size:13px;color:var(--muted)">Akad murabahah, margin tetap, tanpa bunga berjalan. Uang muka Rp {{ number_format($downPayment, 0, ',', '.') }}.</div>
        <table style="width:100%;margin-top:6px"><tbody>@foreach($simulation as $row)<tr><td>{{ $row['months'] }} bulan</td><td style="text-align:right"><b>Rp {{ number_format($row['monthly'], 0, ',', '.') }}</b> / bulan</td></tr>@endforeach</tbody></table>
        <div style="font-size:12px;color:var(--muted);margin-top:4px">Angka akhir ditentukan saat akad dan persetujuan toko.</div></div>
    @endif
    <a class="btn" href="https://wa.me/{{ $settings['whatsapp'] }}?text={{ rawurlencode($orderText) }}" rel="noopener" data-wa>Pesan via WhatsApp</a>
</div>@if($badge)<div class="madeby" style="margin-top:14px">Dibuat dengan R Kasir</div>@endif</div>
<script>document.querySelectorAll('[data-wa]').forEach(function (a) { a.addEventListener('click', function () { if (navigator.sendBeacon) { var f = new FormData(); f.append('product', @json($product->id)); navigator.sendBeacon(@json($links['click']), f); } }); });</script>
</body>
</html>
