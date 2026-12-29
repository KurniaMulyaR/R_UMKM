<!doctype html>
<html lang="id">
<head>
    @php $title = $page ? $page->title.' · '.$tenant->name : 'Blog · '.$tenant->name; $description = $page ? ($page->excerpt ?: \Illuminate\Support\Str::limit(strip_tags((string) $page->body), 150)) : 'Artikel dan kabar terbaru dari '.$tenant->name; @endphp
    @include('catalog._head', ['title' => $title, 'description' => $description, 'canonical' => $pageUrl, 'ogType' => $page && $page->type === 'post' ? 'article' : 'website', 'preview' => false])
</head>
<body>
<div class="wrap"><div class="detail">
    <a href="{{ $links['home'] }}">&larr; {{ $tenant->name }}</a>
    @if($page)
        <h1>{{ $page->title }}</h1>
        @if($page->type === 'post' && $page->published_at)<small class="cat">{{ \Illuminate\Support\Carbon::parse($page->published_at)->format('d M Y') }}</small>@endif
        <div>{{ \App\Support\SitePages::render($page->body) }}</div>
    @else
        <h1>Blog</h1>
        @foreach($posts as $post)<div class="quote"><a href="{{ $links['home'] }}/halaman/{{ $post->slug }}"><b>{{ $post->title }}</b></a><br><small class="cat">{{ \Illuminate\Support\Carbon::parse($post->published_at)->format('d M Y') }}</small>@if($post->excerpt)<p style="margin:6px 0 0">{{ $post->excerpt }}</p>@endif</div>@endforeach
    @endif
    @if($settings['whatsapp'])<p><a class="btn" href="https://wa.me/{{ $settings['whatsapp'] }}" rel="noopener">Hubungi via WhatsApp</a></p>@endif
    @if($nav)<div class="foot">@foreach($nav as $n)<a href="{{ $links['home'] }}{{ $n['path'] }}">{{ $n['label'] }}</a>@if(! $loop->last) · @endif @endforeach</div>@endif
</div>@if($badge)<div class="madeby" style="margin-top:14px">Dibuat dengan R Kasir</div>@endif</div>
</body>
</html>
