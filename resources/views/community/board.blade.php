@extends('layouts.app')
@section('title','Pengumuman komunitas')
@section('crumb','Komunitas')
@section('content')
<div class="page-heading"><div><div class="eyebrow">KOMUNITAS</div><h1>Pengumuman, catatan rilis & bug diketahui</h1></div></div>
@include('community._nav')
@foreach($kinds as $kind => $label)
<h2>{{ $label }}</h2>
@forelse($items[$kind] ?? [] as $a)
<div class="card" style="padding:14px;margin-bottom:10px"><b>{{ $a->title }}</b>@if($a->state) · <span class="badge ok">{{ $bugStates[$a->state] ?? $a->state }}</span>@endif
    <small> · {{ \Illuminate\Support\Carbon::parse($a->published_at)->format('d M Y') }}</small><div style="white-space:pre-line;margin-top:6px">{{ $a->body }}</div></div>
@empty<p class="optional">Belum ada.</p>@endforelse
@endforeach
@endsection
