@extends('layouts.app')
@section('title','Rekomendasi restock')
@section('crumb','Rekomendasi restock')
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.'); $num = fn ($n) => rtrim(rtrim(number_format((float) $n, 2, ',', '.'), '0'), ','); @endphp
<div class="page-heading"><div><div class="eyebrow">PEMBELIAN</div><h1>Rekomendasi restock</h1><p>Dihitung dari penjualan {{ $window }} hari terakhir, stok sekarang, batas minimum, dan barang yang sudah dipesan. Tidak ada yang dipesan sebelum Anda membuat draf dan menyetujuinya.</p></div>
    <a class="btn btn-secondary" href="{{ route('purchasing.index') }}">Kembali</a></div>
@if(session('success'))<div class="alert success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert error">{{ $errors->first() }}</div>@endif
<form method="get" class="card form-card" style="display:flex;gap:12px;flex-wrap:wrap;align-items:end">
    <label>Cakupan stok (hari)<input type="number" name="cover" min="1" max="60" value="{{ $cover }}"></label>
    <label>Waktu kirim pemasok (hari)<input type="number" name="lead" min="0" max="30" value="{{ $lead }}"></label>
    <label>Hitung penjualan (hari)<input type="number" name="window" min="7" max="90" value="{{ $window }}"></label>
    <label class="check-row"><input type="hidden" name="season" value="0"><input type="checkbox" name="season" value="1" @checked($season)> Pertimbangkan pola musiman (dari penjualan tahun lalu)</label>
    <button class="btn btn-secondary">Hitung ulang</button>
</form>
@if(count($rows) === 0)
    <div class="card section-card"><p class="muted">Belum ada produk yang perlu dipesan ulang dengan pengaturan ini.</p></div>
@else
<form method="post" action="{{ route('purchasing.restock.draft') }}" class="card section-card">@csrf
    <input type="hidden" name="lead" value="{{ $lead }}">
    <div class="table-wrap"><table><thead><tr><th></th><th>PRODUK</th><th class="text-right">STOK</th><th class="text-right">JUAL/HARI</th><th class="text-right">JUMLAH PESAN</th><th class="text-right">HARGA BELI</th><th>PEMASOK</th></tr></thead><tbody>
    @foreach($rows as $i => $row)
        <tr>
            <td><input type="checkbox" name="items[{{ $i }}][include]" value="1" @checked($row['supplier_id'] !== null)><input type="hidden" name="items[{{ $i }}][variant_id]" value="{{ $row['variant_id'] }}"></td>
            <td class="td-main">{{ $row['name'] }} @if($row['primary_supplier'])<span class="status">Pemasok utama</span> @endif @if($row['urgent'])<span class="status voided">Mendesak</span>@endif<div class="muted">{{ $row['reason'] }}</div>
                @if(count($row['offers']) > 1)<div class="muted">Harga terakhir: @foreach($row['offers'] as $offer){{ $offer['supplier_name'] }} {{ $rp($offer['unit_cost']) }}@if(! $loop->last) · @endif @endforeach</div>@endif
                @if($row['cheaper'])<div><span class="status">Lebih murah</span> {{ $row['cheaper']['supplier_name'] }} {{ $rp($row['cheaper']['unit_cost']) }} (hemat {{ $num($row['cheaper']['saving_percent']) }}%) <button type="button" class="small-link" data-use-offer data-supplier="{{ $row['cheaper']['supplier_id'] }}" data-cost="{{ $row['cheaper']['unit_cost'] }}">Pakai pemasok ini</button></div>@endif</td>
            <td class="text-right">{{ $num($row['on_hand']) }} {{ $row['unit'] }}</td>
            <td class="text-right">{{ $num($row['daily_rate']) }}</td>
            <td class="text-right"><input type="number" name="items[{{ $i }}][quantity]" value="{{ $row['quantity'] }}" min="0" step="{{ $row['precision'] > 0 ? '0.'.str_repeat('0', $row['precision'] - 1).'1' : '1' }}" style="width:90px"></td>
            <td class="text-right"><input type="number" name="items[{{ $i }}][unit_cost]" value="{{ $row['unit_cost'] }}" min="0" step="0.01" style="width:110px"></td>
            <td><select name="items[{{ $i }}][supplier_id]"><option value="">Pilih pemasok</option>@foreach($suppliers as $supplier)<option value="{{ $supplier->id }}" @selected($supplier->id === $row['supplier_id'])>{{ $supplier->name }}</option>@endforeach</select></td>
        </tr>
    @endforeach
    </tbody></table></div>
    <p class="muted">Pemasok awal adalah pemasok utama yang diatur di halaman produk, atau pemasok pesanan beli terakhir; harga dari pesanan terakhir ke pemasok itu atau modal produk. Jumlah dibulatkan ke kelipatan isi kemasan bila diatur di produk. Pola musiman memakai penjualan tahun lalu dan baru aktif bila datanya cukup. Produk yang sudah ada di draf atau pesanan yang belum diterima dihitung sebagai stok masuk.</p>
    <div class="form-actions"><button class="btn btn-primary">Buat draf PO untuk yang dicentang</button></div>
</form>
@endif
@push('scripts')
<script>
document.querySelectorAll('[data-use-offer]').forEach((button) => button.addEventListener('click', () => {
    const row = button.closest('tr');
    row.querySelector('select[name$="[supplier_id]"]').value = button.dataset.supplier;
    row.querySelector('input[name$="[unit_cost]"]').value = button.dataset.cost;
    button.textContent = 'Dipakai';
}));
</script>
@endpush
@endsection
