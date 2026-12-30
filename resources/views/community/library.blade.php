@extends('layouts.app')
@section('title','Perpustakaan komunitas')
@section('crumb','Komunitas')
@section('content')
<div class="page-heading"><div><div class="eyebrow">KOMUNITAS</div><h1>Perpustakaan panduan, video & templat</h1></div><a class="btn btn-primary" href="{{ route('community.library.create') }}">Bagikan sumber daya</a></div>
@include('community._nav')
<form method="get" class="card" style="padding:12px;margin-bottom:12px;display:flex;gap:8px;flex-wrap:wrap">
    <input name="q" value="{{ $search }}" placeholder="Cari judul atau deskripsi" style="flex:1;min-width:180px">
    <select name="jenis"><option value="">Semua jenis</option>@foreach($kinds as $k => $l)<option value="{{ $k }}" @selected($kind === $k)>{{ $l }}</option>@endforeach</select>
    <select name="kategori"><option value="">Semua kategori</option>@foreach($categories as $k => $l)<option value="{{ $k }}" @selected($category === $k)>{{ $l }}</option>@endforeach</select>
    <button class="btn btn-secondary">Cari</button>
</form>
@if($mine->isNotEmpty())
<div class="card" style="padding:14px;margin-bottom:12px"><h2>Kiriman saya yang belum tampil</h2>
@foreach($mine as $m)<div style="margin:6px 0"><a href="{{ route('community.library.show', $m->id) }}">{{ $m->title }}</a> · <span class="badge">{{ $m->status === 'pending' ? 'Menunggu pemeriksaan' : 'Ditolak' }}</span>@if($m->review_note) <small>Alasan: {{ $m->review_note }}</small>@endif</div>@endforeach</div>
@endif
@forelse($items as $i)
<div class="card" style="padding:14px;margin-bottom:10px"><a href="{{ route('community.library.show', $i->id) }}"><b>{{ $i->title }}</b></a>
    <small> · {{ $kinds[$i->kind] ?? $i->kind }} · {{ $categories[$i->category] ?? $i->category }} · oleh {{ $i->author_name }}@if($i->use_count > 0) · dipakai {{ $i->use_count }}x @endif</small>
    <div>{{ $i->description }}</div></div>
@empty<p class="optional">Belum ada sumber daya yang cocok.</p>@endforelse
{{ $items->links() }}
@endsection
