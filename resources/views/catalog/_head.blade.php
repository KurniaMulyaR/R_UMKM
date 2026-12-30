<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $title }}</title>
<meta name="description" content="{{ $description }}">
<link rel="canonical" href="{{ $canonical }}">
<meta property="og:title" content="{{ $title }}"><meta property="og:description" content="{{ $description }}"><meta property="og:type" content="{{ $ogType }}"><meta property="og:url" content="{{ $canonical }}"><meta property="og:site_name" content="{{ $tenant->name }}">
@php $ogImageUrl = $ogImage ?? ($site['cover_path'] ? $links['asset']('cover') : null); @endphp
@if($ogImageUrl)<meta property="og:image" content="{{ $ogImageUrl }}"><meta name="twitter:card" content="summary_large_image">@endif
@if(! empty($preview))<meta name="robots" content="noindex,nofollow">@endif
<link rel="stylesheet" href="{{ asset('css/catalog.css') }}">
<style>:root{--brand:{{ $site['brand_color'] }};--brand-ink:{{ \App\Support\SiteBuilder::contrastInk($site['brand_color']) }};--btn-radius:{{ \App\Support\SiteBuilder::buttonRadius($site['button_style']) }}}
body{font-family:{!! \App\Support\SiteBuilder::fontStack($site['font']) !!}}.btn{border-radius:var(--btn-radius)}
.cover{height:180px;background-size:cover;background-position:center;border-radius:0 0 18px 18px}.logo{height:56px;border-radius:12px;margin-bottom:10px}.block{margin:22px 0}.block h2{font-size:20px;margin:0 0 10px}
.quote{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:12px 14px;margin-bottom:8px}.madeby{padding:0 0 100px;color:var(--muted);font-size:12px;text-align:center}</style>
@if(! empty($site['custom_css']) && \App\Support\CustomDomains::allowedForPlan($tenant))<style>{!! $site['custom_css'] !!}</style>@endif
<script type="application/ld+json">{!! json_encode($jsonLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
