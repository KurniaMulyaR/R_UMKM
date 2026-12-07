@extends('layouts.app')
@section('title','Batch & kedaluwarsa')
@section('crumb','Batch & kedaluwarsa')
@section('content')
@php $num = fn ($value) => rtrim(rtrim(number_format((float) $value, 4, ',', '.'), '0'), ','); @endphp
<div class="page-heading"><div><div class="eyebrow">DATA USAHA</div><h1>Batch & kedaluwarsa</h1><p>Penjualan mengambil batch yang paling cepat kedaluwarsa lebih dulu (FEFO). Nilai persediaan dan HPP tetap memakai rata-rata bergerak.</p></div></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
@if($drift->isNotEmpty())<div class="alert alert-error">Jumlah batch tidak sama dengan stok untuk: {{ $drift->pluck('name')->join(', ') }}. Matikan lalu nyalakan lagi pelacakan batch produk itu untuk menyamakan, atau selesaikan opname.</div>@endif

<div class="card section-card" style="margin-bottom:20px">
<div class="section-title"><h2>Sudah kedaluwarsa ({{ $expired->count() }})</h2></div>
<div class="table-wrap"><table><thead><tr><th>BARANG</th><th>BATCH</th><th>KEDALUWARSA</th><th>SISA</th><th>NILAI</th><th></th></tr></thead><tbody>
@forelse($expired as $batch)
<tr><td>{{ $batch->name }}</td><td>{{ $batch->batch_number }}</td><td>{{ \Illuminate\Support\Carbon::parse($batch->expires_on)->format('d/m/Y') }} ({{ abs($batch->days_left) }} hari lalu)</td><td>{{ $num($batch->quantity) }} {{ $batch->symbol }}</td><td>Rp {{ number_format($batch->value, 0, ',', '.') }}</td>
<td><form method="post" action="{{ route('batches.write-off', $batch->id) }}" onsubmit="return confirm('Buang seluruh sisa batch ini? Stok berkurang dan jurnal tercatat.')">@csrf<button class="btn btn-secondary">Buang semua</button></form></td></tr>
@empty
<tr><td colspan="6"><div class="empty-state"><b>Tidak ada barang kedaluwarsa</b></div></td></tr>
@endforelse
</tbody></table></div></div>

<div class="card section-card" style="margin-bottom:20px">
<div class="section-title"><h2>Akan kedaluwarsa ({{ $expiring->count() }})</h2>
<div>@foreach([7, 30, 60] as $option)<a class="btn {{ $days === $option ? 'btn-primary' : 'btn-secondary' }}" href="{{ route('batches.index', ['days' => $option]) }}">{{ $option }} hari</a> @endforeach</div></div>
<div class="table-wrap"><table><thead><tr><th>BARANG</th><th>BATCH</th><th>KEDALUWARSA</th><th>SISA</th><th>NILAI</th></tr></thead><tbody>
@forelse($expiring as $batch)
<tr><td>{{ $batch->name }}</td><td>{{ $batch->batch_number }}</td><td>{{ \Illuminate\Support\Carbon::parse($batch->expires_on)->format('d/m/Y') }} ({{ $batch->days_left }} hari lagi)</td><td>{{ $num($batch->quantity) }} {{ $batch->symbol }}</td><td>Rp {{ number_format($batch->value, 0, ',', '.') }}</td></tr>
@empty
<tr><td colspan="5"><div class="empty-state"><b>Tidak ada yang kedaluwarsa dalam {{ $days }} hari</b></div></td></tr>
@endforelse
</tbody></table></div></div>

<div class="card form-card" style="margin-bottom:20px"><h2>Produk yang dilacak batch</h2>
<p class="muted">Produk yang dilacak wajib diisi tanggal kedaluwarsa saat barang diterima. Stok yang sudah ada menjadi batch "AWAL" tanpa tanggal.</p>
<div class="table-wrap"><table><thead><tr><th>PRODUK</th><th>STATUS</th><th></th></tr></thead><tbody>
@foreach($tracking as $product)
<tr><td>{{ $product->name }}<div class="muted">{{ $product->sku }}</div></td><td>{{ $product->track_batch ? 'Dilacak' : 'Tidak dilacak' }}</td>
<td><form method="post" action="{{ route('batches.track', $product->id) }}">@csrf<input type="hidden" name="track" value="{{ $product->track_batch ? 0 : 1 }}"><button class="btn btn-secondary">{{ $product->track_batch ? 'Matikan' : 'Lacak batch' }}</button></form></td></tr>
@endforeach
</tbody></table></div></div>

@if(($currentRole->key ?? '') === 'owner')
<form method="post" action="{{ route('batches.settings') }}" class="card form-card">@csrf @method('PUT')<h2>Pengaturan</h2>
<label class="check-row"><input type="hidden" name="allow_expired_sale" value="0"><input type="checkbox" name="allow_expired_sale" value="1" @checked($allowExpiredSale)> Izinkan menjual batch yang sudah kedaluwarsa</label>
<p class="optional">Bila mati (disarankan), kasir menolak penjualan dari batch yang lewat tanggal.</p>
<div class="form-actions"><button class="btn btn-primary">Simpan</button></div></form>
@endif
@endsection
