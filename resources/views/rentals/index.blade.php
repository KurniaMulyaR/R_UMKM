@extends('layouts.app')
@section('title','Transaksi sewa')
@section('crumb','Sewa alat')
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format((float) $n, 0, ',', '.'); @endphp
<div class="page-heading"><div><div class="eyebrow">SEWA ALAT</div><h1>Transaksi sewa</h1><p>Pantau alat yang sedang disewa, yang jatuh tempo hari ini, dan yang terlambat dikembalikan.</p></div><div style="display:flex;gap:8px;flex-wrap:wrap"><a class="btn btn-secondary" href="{{ route('rentals.items') }}">Daftar alat</a><a class="btn btn-primary" href="{{ route('rentals.create') }}">Sewa baru</a></div></div>
<div class="form-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:12px">
<div class="card" style="padding:14px"><span class="muted">Terlambat</span><div style="font-size:24px"><b>{{ $counts['late'] }}</b></div></div>
<div class="card" style="padding:14px"><span class="muted">Jatuh tempo hari ini</span><div style="font-size:24px"><b>{{ $counts['dueToday'] }}</b></div></div>
<div class="card" style="padding:14px"><span class="muted">Sedang disewa</span><div style="font-size:24px"><b>{{ $counts['active'] }}</b></div></div>
<div class="card" style="padding:14px"><span class="muted">Dipesan (belum diambil)</span><div style="font-size:24px"><b>{{ $counts['booked'] }}</b></div></div>
</div>
<form method="get" class="card form-card" style="margin-bottom:12px"><label>Status<select name="status" onchange="this.form.submit()"><option value="">Semua</option>@foreach($labels as $key => $label)<option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>@endforeach</select></label></form>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>NOMOR</th><th>PEMINJAM</th><th>AMBIL</th><th>KEMBALI</th><th>BIAYA SEWA</th><th>STATUS</th></tr></thead><tbody>
@forelse($rentals as $rental)
<tr><td><a class="td-main" href="{{ route('rentals.show', $rental->id) }}">{{ $rental->rental_number }}</a></td><td>{{ $rental->renter_name }}</td>
<td>{{ \Illuminate\Support\Carbon::parse($rental->starts_at)->format('d/m/Y H:i') }}</td><td>{{ \Illuminate\Support\Carbon::parse($rental->due_at)->format('d/m/Y H:i') }}</td>
<td>{{ $rp($rental->rental_fee) }}</td><td>{{ $labels[$rental->status] ?? $rental->status }}@if($rental->is_late) <b style="color:#b42318">(terlambat)</b>@elseif($rental->due_today) <b>(jatuh tempo hari ini)</b>@endif</td></tr>
@empty
<tr><td colspan="6"><div class="empty-state"><b>Belum ada transaksi sewa</b><span>Tambahkan alat dulu di Daftar alat, lalu buat sewa baru.</span></div></td></tr>
@endforelse
</tbody></table></div></div>
@endsection
