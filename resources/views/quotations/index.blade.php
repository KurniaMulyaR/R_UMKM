@extends('layouts.app')
@section('title','Penawaran harga')
@section('crumb','Penawaran harga')
@section('content')
@php $labels = ['draft' => 'Draf', 'sent' => 'Terkirim', 'accepted' => 'Diterima', 'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan', 'converted' => 'Jadi penjualan']; @endphp
<div class="page-heading"><div><div class="eyebrow">PENJUALAN</div><h1>Penawaran harga</h1><p>Buat penawaran untuk calon pembeli, cetak, lalu ubah menjadi penjualan kredit saat disetujui. Penawaran belum memotong stok.</p></div><a class="btn btn-primary" href="{{ route('quotations.create') }}">Penawaran baru</a></div>
<form method="get" class="card form-card" style="margin-bottom:12px"><label>Status<select name="status" onchange="this.form.submit()"><option value="">Semua</option>@foreach($labels as $key => $label)<option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>@endforeach</select></label></form>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>NOMOR</th><th>PELANGGAN</th><th>TANGGAL</th><th>BERLAKU SAMPAI</th><th>TOTAL</th><th>STATUS</th></tr></thead><tbody>
@forelse($quotations as $quotation)
<tr><td><a class="td-main" href="{{ route('quotations.show', $quotation->id) }}">{{ $quotation->quotation_number }}</a></td><td>{{ $quotation->customer_name ?: '-' }}</td>
<td>{{ \Illuminate\Support\Carbon::parse($quotation->quotation_date)->format('d/m/Y') }}</td><td>{{ \Illuminate\Support\Carbon::parse($quotation->valid_until)->format('d/m/Y') }}</td>
<td>Rp {{ number_format((float) $quotation->grand_total, 0, ',', '.') }}</td><td>{{ $labels[$quotation->status] ?? $quotation->status }}@if($quotation->is_expired) <span class="muted">(kedaluwarsa)</span>@endif</td></tr>
@empty
<tr><td colspan="6"><div class="empty-state"><b>Belum ada penawaran</b><span>Buat penawaran pertama untuk calon pembeli.</span></div></td></tr>
@endforelse
</tbody></table></div></div>
@endsection
