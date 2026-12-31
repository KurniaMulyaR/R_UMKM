@extends('layouts.app')
@section('title','Notifikasi komunitas')
@section('crumb','Komunitas')
@section('content')
<div class="page-heading"><div><div class="eyebrow">KOMUNITAS</div><h1>Notifikasi</h1></div></div>
@include('community._nav')
@if($errors->any())<div class="alert error">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ route('community.notifications.email') }}" class="card" style="padding:12px;margin-bottom:12px;display:flex;gap:10px;align-items:center">@csrf
    <label style="flex-direction:row;gap:8px;align-items:center"><input type="checkbox" name="enabled" value="1" @checked($emailOptin) onchange="this.form.submit()"> Kirim juga ke email (maksimal 5 per jam)@unless($hasEmail) <span class="optional">akun belum punya email</span>@endunless</label><noscript><button class="btn btn-secondary">Simpan</button></noscript></form>
@forelse($items as $n)
<div class="card" style="padding:12px;margin-bottom:8px;@if(! $n->read_at)border-left:4px solid #0f7a55 @endif">@if($n->post_id)<a href="{{ route('community.show', $n->post_id) }}">{{ $n->text }}</a>@else{{ $n->text }}@endif
    <small> · {{ \Illuminate\Support\Carbon::parse($n->created_at)->diffForHumans() }}</small></div>
@empty<p class="optional">Belum ada notifikasi.</p>@endforelse
@endsection
