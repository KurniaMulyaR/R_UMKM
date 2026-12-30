@extends('layouts.app')
@section('title', $item->title)
@section('crumb','Komunitas')
@section('content')
<div class="page-heading"><div><div class="eyebrow">{{ strtoupper($kinds[$item->kind] ?? $item->kind) }}</div><h1>{{ $item->title }}</h1></div></div>
@include('community._nav')
<div class="card" style="padding:16px">
    <small>{{ $categories[$item->category] ?? $item->category }} · oleh {{ $item->author_name }}@if($item->business_name) ({{ $item->business_name }})@endif · dipakai {{ $item->use_count }}x</small>
    @if($item->status !== 'approved')<p><span class="badge">{{ $item->status === 'pending' ? 'Menunggu pemeriksaan moderator' : 'Ditolak' }}</span> @if($item->review_note) {{ $item->review_note }} @endif</p>@endif
    <p>{{ $item->description }}</p>
    @if($item->url)<p><a href="{{ $item->url }}" target="_blank" rel="noopener noreferrer nofollow">Tonton video</a></p>@endif
    @if($item->body)<div style="white-space:pre-line;background:var(--surface-2,#f6f6f6);padding:12px;border-radius:8px">{{ $item->body }}</div>@endif
    <div class="form-actions" style="margin-top:12px">
        @if($item->status === 'approved' && $item->body)<a class="btn btn-primary" href="{{ route('community.library.download', $item->id) }}">Unduh teks</a>@endif
        @if($item->user_id === auth()->id())<form method="post" action="{{ route('community.library.destroy', $item->id) }}" onsubmit="return confirm('Hapus sumber daya ini?')">@csrf @method('DELETE')<button class="btn btn-secondary">Hapus</button></form>@endif
    </div>
    <p class="optional">Pendapat anggota, bukan nasihat resmi R Tech. Periksa ulang sebelum dipakai untuk usahamu.</p>
</div>
@endsection
