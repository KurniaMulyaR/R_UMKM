@extends('layouts.platform')
@section('title', $types[$item->type] ?? $item->type)
@section('content')
<div class="page-heading"><div><div class="eyebrow">LAYANAN · {{ $item->tenant_name }}</div><h1>{{ $types[$item->type] ?? $item->type }}</h1><p>Status {{ $statuses[$item->status] ?? $item->status }}</p></div></div>
<div class="card form-card" style="margin-bottom:16px"><h2>Detail permintaan</h2>
    @foreach($payload as $k => $v)<p><b>{{ $k }}</b>: {{ is_scalar($v) ? $v : json_encode($v) }}</p>@endforeach
    @if($identity)<h3>Data pemilik (untuk registrar)</h3>
        <p>Nama: {{ $identity['name'] ?? '' }}<br>NIK/NPWP: {{ $identity['id_number'] ?? '' }}<br>Alamat: {{ $identity['address'] ?? '' }}<br>Telepon: {{ $identity['phone'] ?? '' }}</p>
        <p class="optional">Data ini dihapus otomatis saat permintaan ditandai selesai atau dibatalkan. Jangan disalin ke chat atau catatan.</p>@endif</div>
@if(! in_array($item->status, ['done', 'cancelled'], true))
<div class="card form-card"><form method="post" action="{{ route('platform.tickets.site-services.update', $item->id) }}">@csrf
    <label>Status<select name="status">@foreach($statuses as $k => $l)<option value="{{ $k }}" @selected($item->status === $k)>{{ $l }}</option>@endforeach</select></label>
    <label>Harga penawaran (Rp)<input type="number" name="quoted_price" min="0" value="{{ $item->quoted_price }}"></label>
    @if($item->type === 'domain_purchase')<label>Registrar<input name="registrar" maxlength="60"></label><label>Kedaluwarsa domain<input type="date" name="expires_on"></label>@endif
    <label>Catatan<textarea name="admin_note" rows="3" maxlength="1000">{{ $item->admin_note }}</textarea></label>
    <div class="form-actions"><button class="btn btn-primary">Simpan</button></div></form></div>
@endif
@endsection
