@extends('layouts.app')
@section('title','Notifikasi komunitas')
@section('crumb','Komunitas')
@section('content')
<div class="page-heading"><div><div class="eyebrow">KOMUNITAS</div><h1>Notifikasi</h1></div></div>
@include('community._nav')
@forelse($items as $n)
<div class="card" style="padding:12px;margin-bottom:8px;@if(! $n->read_at)border-left:4px solid #0f7a55 @endif">@if($n->post_id)<a href="{{ route('community.show', $n->post_id) }}">{{ $n->text }}</a>@else{{ $n->text }}@endif
    <small> · {{ \Illuminate\Support\Carbon::parse($n->created_at)->diffForHumans() }}</small></div>
@empty<p class="optional">Belum ada notifikasi.</p>@endforelse
@endsection
