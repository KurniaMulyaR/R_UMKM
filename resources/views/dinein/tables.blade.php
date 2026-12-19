@extends('layouts.app')
@section('title','Dine-in')
@section('crumb','Dine-in')
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.'); @endphp
<div class="page-heading"><div><div class="eyebrow">DINE-IN</div><h1>Denah meja</h1><p>Pilih meja untuk membuka atau melanjutkan pesanan.</p></div>
<div style="display:flex;gap:8px"><a class="btn btn-secondary" href="{{ route('dinein.kitchen') }}">Layar dapur</a>@if(in_array($currentRole->key ?? '', ['owner','manager'], true))<a class="btn btn-secondary" href="{{ route('dinein.setup') }}">Pengaturan</a>@endif</div></div>
@if(session('success'))<div class="alert success">{{ session('success') }}@if(session('paid_sale_id')) <a href="{{ route('documents.thermal', ['id' => session('paid_sale_id')]) }}" target="_blank" rel="noopener">Cetak struk</a>@endif</div>@endif
@if($errors->any())<div class="alert error">{{ $errors->first() }}</div>@endif
@forelse($areas as $area)
<div class="card section-card" style="margin-bottom:12px"><h2>{{ $area->name }}</h2>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px">
@foreach($tables[$area->id] ?? [] as $table)
@php $order = $byTable[$table->id] ?? null; $total = $order ? ($totals[$order->id]->total ?? 0) : 0; $state = ! $order ? 'Kosong' : ($order->bill_requested_at ? 'Menunggu bayar' : 'Terisi'); @endphp
<form method="post" action="{{ route('dinein.open', $table->id) }}">@csrf
<button class="card" style="width:100%;text-align:left;padding:12px;cursor:pointer;{{ $order ? 'border:2px solid '.($order->bill_requested_at ? '#d97706' : '#0f766e') : '' }}">
<b>{{ $table->name }}</b><div class="muted">{{ $table->seats }} kursi</div><div>{{ $state }}</div>@if($order)<div class="muted">{{ $order->order_number }} · {{ $rp($total) }}</div>@endif</button></form>
@endforeach
@if(empty($tables[$area->id]))<span class="muted">Belum ada meja di area ini.</span>@endif
</div></div>
@empty
<div class="card"><div class="empty-state"><b>Belum ada area dan meja</b><span>Tambahkan area dan meja di Pengaturan dine-in.</span></div></div>
@endforelse
<div class="card section-card"><h2>Tanpa meja (bungkus / antar)</h2>
@foreach($loose as $order)<p><a href="{{ route('dinein.order', $order->id) }}">{{ $order->order_number }}</a> <span class="muted">{{ $order->note }}</span></p>@endforeach
<form method="post" action="{{ route('dinein.open-loose') }}" style="display:flex;gap:8px;align-items:end">@csrf<label>Catatan<input name="note" maxlength="255" placeholder="Nama pemesan"></label><button class="btn btn-secondary">Buat pesanan</button></form></div>
@endsection
