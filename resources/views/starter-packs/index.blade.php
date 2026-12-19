@extends('layouts.app')
@section('title','Paket awal usaha')
@section('crumb','Paket awal usaha')
@section('content')
<div class="page-heading"><div><div class="eyebrow">PENGATURAN</div><h1>Paket awal per jenis usaha</h1><p>Menambahkan satuan, kategori produk, akun biaya, balasan cepat, dan catatan kaki dokumen yang umum dipakai. Data yang sudah ada tidak diubah dan paket aman dipasang berulang.</p></div></div>
@if(session('success'))<div class="alert success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert error">{{ $errors->first() }}</div>@endif
<div class="grid-2">
@foreach($packs as $key => $pack)
    @php($plan = $pack['plan'])
    @php($pending = count($plan['units']) + count($plan['categories']) + count($plan['expense_accounts']) + count($plan['quick_replies']) + ($plan['document_footer'] !== null ? 1 : 0))
    <section class="card">
        <h2>{{ $pack['label'] }} @if($recommended === $key)<span class="badge">Sesuai usaha Anda</span>@endif</h2>
        <p class="muted">{{ $pack['summary'] }}</p>
        @if($pack['applied_at'])<p class="muted">Terakhir dipasang {{ $pack['applied_at'] }}.</p>@endif
        @if($pending === 0)
            <p>Semua isi paket ini sudah ada di usaha Anda.</p>
        @else
            <ul>
                @if($plan['units'])<li>Satuan: {{ implode(', ', $plan['units']) }}</li>@endif
                @if($plan['categories'])<li>Kategori produk: {{ implode(', ', $plan['categories']) }}</li>@endif
                @if($plan['expense_accounts'])<li>Akun biaya: {{ implode(', ', $plan['expense_accounts']) }}</li>@endif
                @if($plan['quick_replies'])<li>Balasan cepat: {{ implode(', ', array_keys($plan['quick_replies'])) }}</li>@endif
                @if($plan['document_footer'] !== null)<li>Catatan kaki dokumen: {{ $plan['document_footer'] }}</li>@endif
            </ul>
        @endif
        @if($pack['modules'])<p class="muted">Modul yang berguna: {{ implode(', ', $pack['modules']) }}</p>@endif
        <form method="post" action="{{ route('settings.starter-pack.apply') }}">@csrf
            <input type="hidden" name="pack" value="{{ $key }}">
            <button class="btn btn-primary" @disabled($pending === 0)>Pasang paket</button>
        </form>
    </section>
@endforeach
</div>
@endsection
