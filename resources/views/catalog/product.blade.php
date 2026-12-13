<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    @php $metaDescription = $product->description ? \Illuminate\Support\Str::limit($product->description, 150) : $product->name.' di '.$tenant->name; @endphp
    <title>{{ $product->name }} · {{ $tenant->name }}</title>
    <meta name="description" content="{{ $metaDescription }}">
    <link rel="canonical" href="{{ route('catalog.product', [$tenant->slug, $product->id]) }}">
    <meta property="og:title" content="{{ $product->name }} · {{ $tenant->name }}"><meta property="og:description" content="{{ $metaDescription }}"><meta property="og:type" content="product">
    <link rel="stylesheet" href="{{ asset('css/catalog.css') }}">
</head>
<body>
@php $orderText = 'Halo '.$tenant->name.', saya mau pesan '.$product->name.' (Rp '.number_format($product->price, 0, ',', '.').'). Apakah tersedia?'; @endphp
<div class="wrap"><div class="detail">
    <a href="{{ route('catalog.public', $tenant->slug) }}">&larr; {{ $tenant->name }}</a>
    @if($product->category_name)<div class="cat" style="margin-top:14px">{{ $product->category_name }}</div>@endif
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
    <a class="btn" href="https://wa.me/{{ $settings['whatsapp'] }}?text={{ rawurlencode($orderText) }}" rel="noopener">Pesan via WhatsApp</a>
</div></div>
</body>
</html>
