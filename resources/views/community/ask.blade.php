@extends('layouts.app')
@section('title','Tanya AI komunitas')
@section('crumb','Komunitas')
@section('content')
<div class="page-heading"><div><div class="eyebrow">KOMUNITAS</div><h1>Tanya AI dari dokumentasi & diskusi</h1></div></div>
@include('community._nav')
<div class="card form-card"><form method="post" action="{{ route('community.ask.send') }}">@csrf
    <label>Pertanyaan<input name="question" value="{{ old('question', $question) }}" required minlength="8" maxlength="300" placeholder="Contoh: bagaimana cara retur barang di kasir?"></label>
    @if($errors->any())<div class="alert error">{{ $errors->first() }}</div>@endif
    <p class="optional">Jawaban hanya dari pengumuman resmi, balasan tim, jawaban terbaik, dan panduan komunitas yang sudah disetujui, lengkap dengan tautan sumber. Soal pajak, hukum, dan syariah hanya dijawab bila ada sumber resmi. Memakai kuota asisten AI tokomu.</p>
    <div class="form-actions"><button class="btn btn-primary">Tanya</button></div></form></div>
@if($result)
<div class="card" style="padding:16px"><h2>{{ $result['status'] === 'answered' ? 'Jawaban' : 'Belum bisa dijawab' }}</h2><p>{{ $result['text'] }}</p>
@if($result['sources'])<b>Sumber</b><ul>@foreach($result['sources'] as $s)<li><a href="{{ $s['url'] }}">{{ $s['title'] }}</a> <small>{{ $s['official'] ? 'resmi' : 'pendapat anggota' }}</small></li>@endforeach</ul>@endif
@if($result['status'] !== 'answered')<a class="btn btn-secondary" href="{{ route('community.create') }}">Tulis di forum</a>@endif</div>
@endif
@endsection
