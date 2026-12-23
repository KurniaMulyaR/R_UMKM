@extends('layouts.app')
@section('title','Asisten AI')
@section('crumb','Asisten AI')
@section('content')
@php $left = max(0, $quota - $used); @endphp
<div class="page-heading"><div><div class="eyebrow">ASISTEN AI</div><h1>Tanya data usaha Anda</h1><p>Tanya dengan bahasa biasa. AI hanya membaca laporan usaha ini, tidak mengubah data, dan setiap angka disertai tautan ke laporan asalnya.</p></div>
    <div style="display:flex;gap:8px"><a class="btn btn-secondary" href="{{ route('ai.insights') }}">Temuan &amp; saran harga</a><a class="btn btn-secondary" href="{{ route('ai.summaries') }}">Ringkasan otomatis</a>@if($isOwner)<a class="btn btn-secondary" href="{{ route('ai.settings') }}">Pengaturan</a>@endif</div></div>
@if($errors->any())<div class="alert error">{{ $errors->first() }}</div>@endif
@if(! $ready)
    <div class="card section-card"><h2>Asisten belum aktif</h2><p class="muted">{{ $isOwner ? 'Isi kunci API Claude dan aktifkan asisten di Pengaturan.' : 'Minta pemilik usaha mengaktifkannya di Pengaturan Asisten AI.' }}</p></div>
@else
    <form method="post" action="{{ route('ai.ask') }}" class="card form-card">@csrf
        <label>Pertanyaan <span class="optional">sisa kuota bulan ini: {{ number_format($left, 0, ',', '.') }} dari {{ number_format($quota, 0, ',', '.') }}</span>
            <textarea name="question" rows="3" maxlength="500" required placeholder="Contoh: untung minggu ini berapa? Produk apa yang paling laku bulan ini? Stok apa yang mau habis?">{{ old('question') }}</textarea></label>
        <div class="form-actions"><button class="btn btn-primary" @disabled($left <= 0)>Tanya</button></div>
        <p class="muted">Jawaban AI bisa keliru. Cek angka lewat tautan sumber sebelum dipakai mengambil keputusan, dan jangan mengandalkannya untuk nasihat pajak atau hukum.</p>
    </form>
@endif
@foreach($history as $item)
    <div class="card section-card"><div class="muted">{{ \Illuminate\Support\Carbon::parse($item->created_at)->timezone($currentTenant->timezone)->format('d/m/Y H:i') }}</div>
        <h3>{{ $item->question }}</h3>
        <div style="white-space:pre-wrap">{{ $item->answer }}</div>
        @if(count($item->sources))<p class="muted" style="margin-top:10px">Sumber: @foreach($item->sources as $source)<a href="{{ $source['url'] }}">{{ $source['label'] }}</a>{{ ! $loop->last ? ' · ' : '' }}@endforeach</p>@endif
    </div>
@endforeach
@endsection
