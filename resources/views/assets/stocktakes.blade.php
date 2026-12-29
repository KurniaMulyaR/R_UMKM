@extends('layouts.app')
@section('title','Opname aset')
@section('crumb','Opname aset')
@section('content')
<div class="page-heading"><div><div class="eyebrow">ASET USAHA</div><h1>Opname aset</h1><p>Periksa berkala apakah semua aset masih ada dan dalam kondisi baik.</p></div>
    <div class="page-actions"><a class="btn btn-secondary" href="{{ route('assets.index') }}">← Aset usaha</a></div></div>
<form method="post" action="{{ route('assets.stocktakes.store') }}" class="card section-card" style="display:flex;gap:12px;align-items:end;flex-wrap:wrap">@csrf
    <label style="min-width:260px">Judul <span class="optional">opsional</span><input name="title" maxlength="120" placeholder="mis. Opname Januari"></label>
    <button class="btn btn-primary">Mulai opname</button>
    @error('title')<span class="err">{{ $message }}</span>@enderror
</form>
<div class="card section-card">
@forelse($stocktakes as $stocktake)
    <p><a href="{{ route('assets.stocktakes.show', $stocktake->id) }}"><b>{{ $stocktake->title }}</b></a> — {{ $stocktake->status === 'open' ? 'berjalan' : 'selesai' }} · ditemukan {{ $stocktake->found }} dari {{ $stocktake->total }}@if($stocktake->missing > 0), tidak ditemukan {{ $stocktake->missing }}@endif</p>
@empty<p class="muted">Belum ada opname.</p>@endforelse
</div>
@endsection
