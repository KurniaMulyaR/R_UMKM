@extends('layouts.app')
@section('title','Import & ekspor')
@section('crumb','Import & ekspor')
@section('content')
<div class="page-heading"><div><div class="eyebrow">DATA USAHA</div><h1>Import & ekspor</h1><p>Pindahkan data dari Excel ke R Kasir atau unduh data Anda. Unggah CSV atau file Excel (.xlsx, lembar pertama). Untuk CSV di Excel: Simpan sebagai, pilih "CSV UTF-8". Hasil import selalu dipratinjau dulu, tidak ada yang tersimpan sebelum Anda menyetujui.</p></div></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<div class="form-grid" style="grid-template-columns:repeat(auto-fit,minmax(320px,1fr));margin-bottom:20px">
@foreach($types as $type => $label)
<div class="card form-card"><h2>Import {{ strtolower($label) }}</h2>
<p class="muted">Unduh templat, isi, lalu unggah. Maksimal 2.000 baris dan 2 MB per file.</p>
<p><a class="btn btn-secondary" href="{{ route('data-transfer.template', $type) }}">Unduh templat {{ strtolower($label) }}</a></p>
<form method="post" action="{{ route('data-transfer.upload', $type) }}" enctype="multipart/form-data">@csrf
<label>File CSV atau Excel (.xlsx)<input type="file" name="file" accept=".csv,.xlsx,text/csv,text/plain,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required></label>
<div class="form-actions"><button class="btn btn-primary">Unggah & pratinjau</button></div></form></div>
@endforeach
</div>
<div class="card form-card" style="margin-bottom:20px"><h2>Ekspor data</h2>
<p class="muted">Berkas CSV terbuka langsung di Excel atau Google Sheets.</p>
<p><a class="btn btn-secondary" href="{{ route('data-transfer.export.products') }}">Produk & stok</a>
<a class="btn btn-secondary" href="{{ route('data-transfer.export.customers') }}">Pelanggan</a>
<a class="btn btn-secondary" href="{{ route('reports.profit-loss', ['format' => 'csv']) }}">Laba rugi (bulan ini)</a>
<a class="btn btn-secondary" href="{{ route('reports.balance-sheet', ['format' => 'csv']) }}">Neraca</a>
<a class="btn btn-secondary" href="{{ route('customers.aging', ['format' => 'csv']) }}">Umur piutang</a>
<a class="btn btn-secondary" href="{{ route('purchasing.aging', ['format' => 'csv']) }}">Umur utang</a></p>
<form method="get" action="{{ route('data-transfer.export.sales') }}"><div class="form-grid">
<label>Penjualan dari<input type="date" name="from" value="{{ $monthStart }}"></label>
<label>Sampai<input type="date" name="to" value="{{ $today }}"></label></div>
<div class="form-actions"><button class="btn btn-primary">Ekspor penjualan</button></div></form></div>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>WAKTU</th><th>JENIS</th><th>FILE</th><th>BARIS</th><th>VALID</th><th>BERMASALAH</th><th>STATUS</th></tr></thead><tbody>
@forelse($batches as $batch)
<tr><td>{{ \Illuminate\Support\Carbon::parse($batch->created_at)->format('d/m/Y H:i') }}</td><td>{{ $types[$batch->type] ?? $batch->type }}</td>
<td>@if($batch->status === 'cancelled'){{ $batch->filename }}@else<a class="td-main" href="{{ route('data-transfer.preview', $batch->id) }}">{{ $batch->filename }}</a>@endif</td>
<td>{{ $batch->total_rows }}</td><td>{{ $batch->valid_rows }}</td><td>{{ $batch->error_rows }}</td>
<td>{{ ['preview' => 'Menunggu persetujuan', 'completed' => 'Selesai', 'cancelled' => 'Dibatalkan'][$batch->status] ?? $batch->status }}</td></tr>
@empty
<tr><td colspan="7"><div class="empty-state"><b>Belum ada import</b><span>Riwayat import muncul di sini.</span></div></td></tr>
@endforelse
</tbody></table></div></div>
@endsection
