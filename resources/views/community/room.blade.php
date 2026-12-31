@extends('layouts.app')
@section('title', $room->name)
@section('crumb','Komunitas')
@section('content')
<div class="page-heading"><div><div class="eyebrow">RUANG PRIVAT · {{ strtoupper($kinds[$room->kind] ?? $room->kind) }}: {{ strtoupper($room->label) }}</div><h1>{{ $room->name }}</h1></div>
    <a class="btn btn-primary" href="{{ route('community.create', ['ruang' => $room->id]) }}">Tulis di ruang ini</a></div>
@include('community._nav')
@if($errors->any())<div class="alert error">{{ $errors->first() }}</div>@endif
<p>{{ $room->description }}</p>
@if($isOwner)<div class="card" style="padding:12px;margin-bottom:12px">Kode undangan: <b>{{ $room->invite_code }}</b>
    <form method="post" action="{{ route('community.rooms.regenerate', $room->id) }}" style="display:inline" onsubmit="return confirm('Ganti kode? Kode lama tidak berlaku lagi.')">@csrf<button class="btn btn-secondary">Ganti kode</button></form></div>@endif
@forelse($posts as $p)
<div class="card" style="padding:12px;margin-bottom:8px"><a href="{{ route('community.show', $p->id) }}"><b>{{ $p->title }}</b></a><small> · {{ $p->author_name }} · {{ $p->reply_count }} balasan</small></div>
@empty<p class="optional">Belum ada tulisan di ruang ini.</p>@endforelse
{{ $posts->links() }}
<div class="card" style="padding:12px;margin-top:12px"><h2>Anggota ({{ $members->count() }})</h2>
@foreach($members as $m)<div>{{ $m->name }} @if($m->role === 'owner')<span class="badge ok">Pemilik</span>@elseif($isOwner)
    <form method="post" action="{{ route('community.rooms.remove', [$room->id, $m->id]) }}" style="display:inline">@csrf @method('DELETE')<button class="btn btn-secondary">Keluarkan</button></form>@endif</div>@endforeach
@unless($isOwner)<form method="post" action="{{ route('community.rooms.leave', $room->id) }}" style="margin-top:8px">@csrf<button class="btn btn-secondary">Keluar dari ruang</button></form>@endunless</div>
@endsection
