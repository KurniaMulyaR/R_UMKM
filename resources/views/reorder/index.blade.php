@extends('layouts.app')
@section('title','Pesan ulang')
@section('crumb','Pesan ulang')
@section('content')
<div class="page-heading"><div><div class="eyebrow">PEMBELIAN</div><h1>Pesan ulang</h1><p>Barang yang stoknya (ditambah pesanan yang masih jalan) sudah di batas minimum. Draf pesanan beli dibuat per pemasok, tidak pernah terkirim otomatis: Anda tinjau dan setujui sendiri.</p></div></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<form method="post" action="{{ route('reorder.drafts') }}" class="card section-card" style="margin-bottom:20px">@csrf
<div class="section-title"><h2>Saran pesan ({{ $suggestions->count() }})</h2></div>
<div class="table-wrap"><table><thead><tr><th></th><th>BARANG</th><th>STOK</th><th>DIPESAN</th><th>MIN / MAKS</th><th>PEMASOK</th><th>JUMLAH</th></tr></thead><tbody>
@forelse($suggestions as $row)
<tr><td><input type="checkbox" name="items[{{ $row->variant_id }}][selected]" value="1" @checked($row->supplier_id)></td>
<td>{{ $row->name }}<div class="muted">{{ $row->sku }}</div></td><td>{{ rtrim(rtrim(number_format($row->on_hand, 4, ',', '.'), '0'), ',') }} {{ $row->symbol }}</td>
<td>{{ rtrim(rtrim(number_format($row->incoming, 4, ',', '.'), '0'), ',') ?: 0 }}</td>
<td>{{ rtrim(rtrim(number_format($row->min, 4, ',', '.'), '0'), ',') ?: 0 }} / {{ $row->max !== null ? rtrim(rtrim(number_format($row->max, 4, ',', '.'), '0'), ',') : '-' }}</td>
<td>{{ $row->supplier_name ?? 'Belum diatur' }}</td>
<td><input type="number" name="items[{{ $row->variant_id }}][quantity]" min="0.0001" step="any" value="{{ $row->suggested }}" style="width:110px"></td></tr>
@empty
<tr><td colspan="7"><div class="empty-state"><b>Tidak ada yang perlu dipesan</b><span>Atur batas minimum di tabel bawah agar barang muncul di sini.</span></div></td></tr>
@endforelse
</tbody></table></div>
@if($suggestions->isNotEmpty())<div class="form-actions"><button class="btn btn-primary">Buat draf pesanan beli</button></div>@endif
</form>
<form method="post" action="{{ route('reorder.settings') }}" class="card section-card">@csrf @method('PUT')
<div class="section-title"><h2>Batas stok & pemasok utama</h2></div>
<div class="table-wrap"><table><thead><tr><th>BARANG</th><th>STOK</th><th>MINIMUM</th><th>MAKSIMUM</th><th>PEMASOK UTAMA</th></tr></thead><tbody>
@foreach($products as $row)
<tr><td>{{ $row->name }}</td><td>{{ rtrim(rtrim(number_format($row->on_hand, 4, ',', '.'), '0'), ',') ?: 0 }} {{ $row->symbol }}</td>
<td><input type="number" name="rows[{{ $row->product_id }}][min_stock]" min="0" step="any" value="{{ $row->min }}" style="width:100px"></td>
<td><input type="number" name="rows[{{ $row->product_id }}][max_stock]" min="0" step="any" value="{{ $row->max }}" style="width:100px"></td>
<td><select name="rows[{{ $row->product_id }}][supplier_id]"><option value="">Belum diatur</option>@foreach($suppliers as $supplier)<option value="{{ $supplier->id }}" @selected($row->supplier_id === $supplier->id)>{{ $supplier->name }}</option>@endforeach</select></td></tr>
@endforeach
</tbody></table></div>
<div class="form-actions"><button class="btn btn-primary">Simpan batas stok</button></div></form>
@endsection
