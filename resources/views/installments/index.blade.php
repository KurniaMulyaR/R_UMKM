@extends('layouts.app')
@section('title','Akad cicilan')
@section('crumb','Cicilan syariah')
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format((float) $n, 0, ',', '.'); @endphp
<div class="page-heading"><div><div class="eyebrow">CICILAN SYARIAH</div><h1>Akad cicilan</h1><p>Jual beli cicilan dengan akad murabahah: margin disepakati di awal dan tetap sepanjang tenor, tanpa bunga berjalan.</p></div>
<div style="display:flex;gap:8px;flex-wrap:wrap"><a class="btn btn-secondary" href="{{ route('installments.simulate') }}">Simulasi</a><a class="btn btn-secondary" href="{{ route('installments.settings') }}">Pengaturan</a>@if($configured)<a class="btn btn-primary" href="{{ route('installments.create') }}">Pengajuan baru</a>@endif</div></div>
@unless($configured)<div class="alert" style="margin-bottom:12px">Atur tenor dan margin dulu di <a href="{{ route('installments.settings') }}">Pengaturan cicilan</a> sebelum membuat pengajuan.</div>@endunless
<form method="get" class="card form-card" style="margin-bottom:12px"><label>Status<select name="status" onchange="this.form.submit()"><option value="">Semua</option>@foreach($labels as $key => $label)<option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>@endforeach</select></label></form>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>NOMOR</th><th>PELANGGAN</th><th>HARGA JUAL</th><th>TENOR</th><th>STATUS</th><th>KONDISI</th></tr></thead><tbody>
@forelse($contracts as $contract)
<tr><td><a class="td-main" href="{{ route('installments.show', $contract->id) }}">{{ $contract->contract_number }}</a></td><td>{{ $contract->customer_name }}</td><td>{{ $rp($contract->cash_price + $contract->margin_total) }}</td><td>{{ $contract->tenor_months }} bulan</td>
<td>{{ $labels[$contract->status] ?? $contract->status }}</td><td>{{ $contract->health ?? '-' }}</td></tr>
@empty
<tr><td colspan="6"><div class="empty-state"><b>Belum ada akad cicilan</b><span>Buat pengajuan pertama setelah tenor dan margin diatur.</span></div></td></tr>
@endforelse
</tbody></table></div></div>
@endsection
