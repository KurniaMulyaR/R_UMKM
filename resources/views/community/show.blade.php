@extends('layouts.app')
@section('title',$post->title)
@section('crumb','Komunitas')
@section('content')
@php $me = auth()->id(); $isAsker = $post->user_id === $me; @endphp
<div class="page-heading"><div><div class="eyebrow">{{ strtoupper($categories[$post->category] ?? '') }}</div><h1>{{ $post->title }}</h1>
    <p>{{ $kinds[$post->kind] ?? '' }} · {{ $post->author_name }}, {{ $post->business_name }}@foreach($badges[$post->user_id] ?? [] as $b) · <span class="badge ok">{{ $b }}</span>@endforeach
    @if($post->status === 'locked') · <b>Dikunci</b>@endif</p></div></div>
@include('community._nav')
<div class="card" style="padding:16px;margin-bottom:14px">
    @if($post->has_disclaimer)<div class="alert" style="margin-bottom:10px">Pendapat anggota, bukan nasihat resmi. Untuk pajak, hukum, dan syariah, tanyakan ke ahlinya.</div>@endif
    <div style="white-space:pre-line">{{ $post->body }}</div>
    <div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        @if($post->kind === 'feature')
            <form method="post" action="{{ route('community.vote', $post->id) }}">@csrf<button class="btn {{ $votedByMe ? 'btn-primary' : 'btn-secondary' }}">{{ $votedByMe ? '✓ Sudah memilih' : 'Dukung usulan' }} ({{ $post->vote_count }})</button></form>
            @if($post->feature_status)<span class="badge ok">{{ $featureStates[$post->feature_status] ?? '' }}</span>@endif
        @endif
        @if($isAsker)<form method="post" action="{{ route('community.destroy', $post->id) }}" onsubmit="return confirm('Hapus tulisan ini?')">@csrf @method('DELETE')<button class="btn btn-secondary">Hapus</button></form>@endif
        <details><summary class="btn btn-secondary">Laporkan</summary>
            <form method="post" action="{{ route('community.report', ['post', $post->id]) }}">@csrf<input name="reason" required minlength="5" maxlength="300" placeholder="Alasan"><button class="btn btn-secondary">Kirim laporan</button></form></details>
    </div>
</div>
<h2>{{ $replies->count() }} balasan</h2>
@foreach($replies as $r)
<div class="card" style="padding:14px;margin-bottom:10px;@if($post->best_reply_id === $r->id)border-left:4px solid #0f7a55 @endif">
    <small><b>{{ $r->author_name }}</b>, {{ $r->business_name }}
        @if($r->is_official) · <span class="badge ok">Resmi R Kasir</span>@endif
        @foreach($badges[$r->user_id] ?? [] as $b) · <span class="badge ok">{{ $b }}</span>@endforeach
        @if($post->best_reply_id === $r->id) · <span class="badge ok">Jawaban terbaik</span>@endif</small>
    @if($r->has_disclaimer)<div class="alert" style="margin:8px 0">Pendapat anggota, bukan nasihat resmi.</div>@endif
    <div style="white-space:pre-line;margin-top:6px">{{ $r->body }}</div>
    <div style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap">
        @if($r->user_id !== $me)<form method="post" action="{{ route('community.helpful', $r->id) }}">@csrf<button class="btn btn-secondary">{{ in_array($r->id, $helpedByMe, true) ? '✓ ' : '' }}Membantu ({{ $r->helpful_count }})</button></form>@else<small>{{ $r->helpful_count }} membantu</small>@endif
        @if($isAsker && $post->kind === 'question' && $r->user_id !== $me)<form method="post" action="{{ route('community.best', [$post->id, $r->id]) }}">@csrf<button class="btn btn-secondary">{{ $post->best_reply_id === $r->id ? 'Cabut tanda terbaik' : 'Tandai terbaik' }}</button></form>@endif
        <details><summary class="btn btn-secondary">Laporkan</summary>
            <form method="post" action="{{ route('community.report', ['reply', $r->id]) }}">@csrf<input name="reason" required minlength="5" maxlength="300" placeholder="Alasan"><button class="btn btn-secondary">Kirim laporan</button></form></details>
    </div>
</div>
@endforeach
@if($post->status === 'open')
<div class="card form-card"><h2>Tulis balasan</h2><form method="post" action="{{ route('community.reply', $post->id) }}">@csrf
    <label><textarea name="body" rows="4" required minlength="3" maxlength="3000">{{ old('body') }}</textarea></label>
    <p class="optional">Jangan bagikan data pelanggan atau penjualan pribadi. Nasihat pajak, hukum, dan syariah dari anggota akan diberi penanda otomatis.</p>
    <div class="form-actions"><button class="btn btn-primary">Kirim balasan</button></div></form></div>
@else<p class="optional">Diskusi ini dikunci.</p>@endif
@endsection
