@extends('layouts.app')
@section('title','Layar dapur')
@section('crumb','Dine-in')
@push('head')<meta http-equiv="refresh" content="15">@endpush
@section('content')
@php $next = ['new' => ['preparing', 'Mulai proses'], 'preparing' => ['ready', 'Siap saji'], 'ready' => ['done', 'Sudah diantar']]; $statusLabel = ['new' => 'Baru', 'preparing' => 'Diproses', 'ready' => 'Siap']; @endphp
<div class="page-heading"><div><div class="eyebrow">DINE-IN</div><h1>Layar dapur</h1><p>Menyegarkan otomatis tiap 15 detik. Tiap stasiun hanya melihat item miliknya.</p></div><a class="btn btn-secondary" href="{{ route('dinein.tables') }}">Denah meja</a></div>
<form method="get" class="card form-card" style="margin-bottom:12px"><label>Stasiun<select name="station" onchange="this.form.submit()"><option value="">Semua</option>@foreach($stationList as $station)<option value="{{ $station->id }}" @selected($stationId === $station->id)>{{ $station->name }}</option>@endforeach<option value="none" @selected($stationId === 'none')>Tanpa stasiun</option></select></label></form>
@if($errors->any())<div class="alert error">{{ $errors->first() }}</div>@endif
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:12px">
@forelse($tickets as $ticket)
<div class="card" style="padding:12px;border-top:4px solid {{ ['new' => '#dc2626', 'preparing' => '#d97706', 'ready' => '#0f766e'][$ticket->status] }}">
<div style="display:flex;justify-content:space-between"><b>{{ $ticket->ticket_number }} · {{ $ticket->table_label }}</b><span>{{ \Illuminate\Support\Carbon::parse($ticket->sent_at)->format('H:i') }}</span></div>
<div class="muted">{{ $ticket->kitchen_station_id ? ($stations[$ticket->kitchen_station_id]->name ?? '') : 'Dapur' }} · {{ $statusLabel[$ticket->status] }}</div>
<ul style="margin:8px 0">@foreach($items[$ticket->id] ?? [] as $item)<li><b>{{ (float) $item->quantity }}×</b> {{ $item->name }}@foreach($item->modifier_list as $mod)<div class="muted">+ {{ $mod['name'] }}</div>@endforeach @if($item->note)<div class="muted">Catatan: {{ $item->note }}</div>@endif</li>@endforeach</ul>
<div style="display:flex;gap:8px"><form method="post" action="{{ route('dinein.ticket.status', $ticket->id) }}">@csrf<input type="hidden" name="status" value="{{ $next[$ticket->status][0] }}"><button class="btn btn-primary">{{ $next[$ticket->status][1] }}</button></form>
<a class="btn btn-secondary" href="{{ route('dinein.ticket.print', $ticket->id) }}" target="_blank" rel="noopener">Cetak</a></div></div>
@empty<div class="card"><div class="empty-state"><b>Tidak ada tiket aktif</b><span>Tiket muncul saat pesanan dikirim ke dapur.</span></div></div>@endforelse
</div>
@endsection
