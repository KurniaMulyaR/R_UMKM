@extends('layouts.app')
@section('title',$post->title)
@section('crumb','Komunitas')
@section('content')
@php $me = auth()->id(); $isAsker = $post->user_id === $me; @endphp
<div class="page-heading"><div><div class="eyebrow">{{ strtoupper($categories[$post->category] ?? '') }}</div><h1>{{ $post->title }}</h1>
    <p>{{ $kinds[$post->kind] ?? '' }} · {{ $post->author_name }}, {{ $post->business_name }}@foreach($badges[$post->user_id] ?? [] as $b) · <span class="badge ok">{{ $b }}</span>@endforeach
    @if($post->status === 'locked') · <b>Dikunci</b>@endif @if($post->status === 'hidden') · <b>Disembunyikan</b>@endif @if($post->is_pinned) · <b>Disematkan</b>@endif</p></div></div>
@include('community._nav')
<div class="card" style="padding:16px;margin-bottom:14px">
    @if($post->has_disclaimer)<div class="alert" style="margin-bottom:10px">Pendapat anggota, bukan nasihat resmi. Untuk pajak, hukum, dan syariah, tanyakan ke ahlinya.</div>@endif
    <div style="white-space:pre-line">{{ $post->body }}</div>
    @foreach($images as $imageId)<a href="{{ route('community.image', $imageId) }}" target="_blank" rel="noopener"><img src="{{ route('community.image', $imageId) }}" alt="Tangkapan layar" loading="lazy" style="max-width:240px;max-height:200px;margin:8px 8px 0 0;border-radius:8px;border:1px solid #ddd"></a>@endforeach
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
@if($modLevel)
<div class="card" style="padding:12px;margin-bottom:12px;border-left:4px solid #b45309"><b>Moderasi ({{ $modLevel === 'staff' ? 'tim R Tech' : 'pengguna senior' }})</b>
    <form method="post" action="{{ route('community.mod.post', $post->id) }}" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:6px">@csrf
        @if($post->status === 'hidden')<button class="btn btn-secondary" name="action" value="restore">Pulihkan</button>@else<button class="btn btn-secondary" name="action" value="hide">Sembunyikan</button>@endif
        @if($post->status === 'locked')<button class="btn btn-secondary" name="action" value="unlock">Buka kunci</button>@elseif($post->status === 'open')<button class="btn btn-secondary" name="action" value="lock">Kunci</button>@endif
        @if($modLevel === 'staff')<button class="btn btn-secondary" name="action" value="{{ $post->is_pinned ? 'unpin' : 'pin' }}">{{ $post->is_pinned ? 'Lepas sematan' : 'Sematkan' }}</button>@endif</form>
    @if($modLevel === 'staff' && $post->status !== 'hidden')<form method="post" action="{{ route('community.mod.official', $post->id) }}" style="margin-top:8px">@csrf<textarea name="body" rows="3" required minlength="3" maxlength="3000" placeholder="Balasan resmi tim R Kasir"></textarea><button class="btn btn-primary">Kirim balasan resmi</button></form>@endif</div>
@endif
<h2>{{ $replies->count() }} balasan</h2>
@foreach($replies as $r)
<div class="card" style="padding:14px;margin-bottom:10px;@if($post->best_reply_id === $r->id)border-left:4px solid #0f7a55 @endif">
    <small><b>{{ $r->author_name }}</b>, {{ $r->business_name }}
        @if($r->is_official) · <span class="badge ok">Resmi R Kasir</span>@endif
        @foreach($badges[$r->user_id] ?? [] as $b) · <span class="badge ok">{{ $b }}</span>@endforeach
        @if($post->best_reply_id === $r->id) · <span class="badge ok">Jawaban terbaik</span>@endif</small>
    @if($r->has_disclaimer)<div class="alert" style="margin:8px 0">Pendapat anggota, bukan nasihat resmi.</div>@endif
    @if($r->status === 'hidden')<div class="alert" style="margin:8px 0">Balasan ini disembunyikan.</div>@endif
    <div style="white-space:pre-line;margin-top:6px">{{ $r->body }}</div>
    @foreach($replyImages[$r->id] ?? [] as $imageId)<a href="{{ route('community.image', $imageId) }}" target="_blank" rel="noopener"><img src="{{ route('community.image', $imageId) }}" alt="Tangkapan layar" loading="lazy" style="max-width:200px;max-height:160px;margin:6px 6px 0 0;border-radius:8px;border:1px solid #ddd"></a>@endforeach
    @if($modLevel)<form method="post" action="{{ route('community.mod.reply', $r->id) }}" style="margin-top:6px">@csrf<button class="btn btn-secondary" name="action" value="{{ $r->status === 'hidden' ? 'restore' : 'hide' }}">{{ $r->status === 'hidden' ? 'Pulihkan balasan' : 'Sembunyikan balasan' }}</button></form>@endif
    <div style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap">
        @if($r->user_id !== $me)<form method="post" action="{{ route('community.helpful', $r->id) }}">@csrf<button class="btn btn-secondary">{{ in_array($r->id, $helpedByMe, true) ? '✓ ' : '' }}Membantu ({{ $r->helpful_count }})</button></form>@else<small>{{ $r->helpful_count }} membantu</small>@endif
        @if($isAsker && $post->kind === 'question' && $r->user_id !== $me)<form method="post" action="{{ route('community.best', [$post->id, $r->id]) }}">@csrf<button class="btn btn-secondary">{{ $post->best_reply_id === $r->id ? 'Cabut tanda terbaik' : 'Tandai terbaik' }}</button></form>@endif
        <details><summary class="btn btn-secondary">Laporkan</summary>
            <form method="post" action="{{ route('community.report', ['reply', $r->id]) }}">@csrf<input name="reason" required minlength="5" maxlength="300" placeholder="Alasan"><button class="btn btn-secondary">Kirim laporan</button></form></details>
    </div>
</div>
@endforeach
@if($post->status === 'open')
<div class="card form-card"><h2>Tulis balasan</h2><form method="post" action="{{ route('community.reply', $post->id) }}" enctype="multipart/form-data">@csrf
    <label><textarea name="body" rows="4" required minlength="3" maxlength="3000">{{ old('body') }}</textarea></label>
    <label>Tangkapan layar <span class="optional">opsional, maksimal 2 gambar</span><input type="file" name="images[]" accept="image/*" multiple></label>
    <label style="flex-direction:row;gap:8px;align-items:center"><input type="checkbox" name="redacted" value="1"> Saya sudah menyamarkan data pelanggan, nomor telepon, dan angka penjualan pribadi di gambar.</label>
    @error('redacted')<div class="alert error">{{ $message }}</div>@enderror
    <p class="optional">Jangan bagikan data pelanggan atau penjualan pribadi. Nasihat pajak, hukum, dan syariah dari anggota akan diberi penanda otomatis.</p>
    <div class="form-actions"><button class="btn btn-primary">Kirim balasan</button></div></form></div>
@else<p class="optional">Diskusi ini dikunci.</p>@endif
@endsection
