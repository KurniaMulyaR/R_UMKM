@extends('layouts.app')
@section('title','Laporan sewa')
@section('crumb','Sewa alat')
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format((float) $n, 0, ',', '.'); @endphp
<div class="page-heading"><div><div class="eyebrow">SEWA ALAT</div><h1>Laporan sewa</h1><p>{{ $monthLabel }}: pendapatan, denda, biaya kerusakan, dan utilisasi per alat.</p></div><a class="btn btn-secondary" href="{{ route('rentals.index') }}">← Transaksi sewa</a></div>
<form method="get" class="card form-card" style="margin-bottom:12px"><label>Bulan<input type="month" name="month" value="{{ $month }}" onchange="this.form.submit()"></label></form>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>ALAT</th><th>SEWA</th><th>PENDAPATAN SEWA</th><th>DENDA TERLAMBAT</th><th>BIAYA KERUSAKAN</th><th>UTILISASI</th></tr></thead><tbody>
@forelse($rows as $row)
<tr><td>{{ $row->name }}</td><td>{{ $row->rentals }}</td><td>{{ $rp($row->revenue) }}</td><td>{{ $rp($row->late) }}</td><td>{{ $rp($row->damage) }}</td><td>{{ number_format($row->utilization, 1, ',', '.') }}%</td></tr>
@empty
<tr><td colspan="6"><div class="empty-state"><b>Belum ada sewa bulan ini</b></div></td></tr>
@endforelse
</tbody></table></div></div>
<h2 style="margin-top:20px">Alat yang sedang disewa</h2>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>ALAT</th><th>UNIT</th><th>PEMINJAM</th><th>JATUH TEMPO</th></tr></thead><tbody>
@forelse($out as $row)
<tr><td>{{ $row->item_name }}</td><td>{{ $row->unit_code }}</td><td><a href="{{ route('rentals.show', $row->rental_id) }}">{{ $row->renter_name }}</a></td><td>{{ \Illuminate\Support\Carbon::parse($row->due_at)->format('d/m/Y H:i') }}</td></tr>
@empty
<tr><td colspan="4" class="muted">Tidak ada.</td></tr>
@endforelse
</tbody></table></div></div>
@endsection
