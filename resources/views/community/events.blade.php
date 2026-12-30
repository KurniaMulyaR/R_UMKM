@extends('layouts.app')
@section('title','Acara komunitas')
@section('crumb','Komunitas')
@section('content')
<div class="page-heading"><div><div class="eyebrow">KOMUNITAS</div><h1>Acara: tanya jawab daring & kopdar kota</h1></div></div>
@include('community._nav')
@if($errors->any())<div class="alert error">{{ $errors->first() }}</div>@endif
@forelse($events as $e)
@php($joined = in_array($e->id, $mine, true))
<div class="card" style="padding:14px;margin-bottom:10px"><b>{{ $e->title }}</b> <span class="badge">{{ $kinds[$e->kind] ?? $e->kind }}</span>
    <div><small>{{ \Illuminate\Support\Carbon::parse($e->starts_at)->format('d M Y H:i') }} WIB @if($e->city) · {{ $e->city }}@endif @if($e->venue) · {{ $e->venue }}@endif · {{ $counts[$e->id] ?? 0 }} terdaftar @if($e->capacity) dari {{ $e->capacity }} @endif</small></div>
    <div style="white-space:pre-line">{{ $e->description }}</div>
    @if($joined && $e->link)<p>Tautan sesi: <a href="{{ $e->link }}" target="_blank" rel="noopener noreferrer">{{ $e->link }}</a></p>@elseif($e->link)<p class="optional">Tautan sesi tampil setelah kamu mendaftar.</p>@endif
    <form method="post" action="{{ route('community.events.toggle', $e->id) }}">@csrf<button class="btn {{ $joined ? 'btn-secondary' : 'btn-primary' }}">{{ $joined ? 'Batalkan pendaftaran' : 'Daftar' }}</button></form></div>
@empty<p class="optional">Belum ada acara terjadwal.</p>@endforelse
@endsection
