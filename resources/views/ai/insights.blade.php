@extends('layouts.app')
@section('title','Temuan & saran harga')
@section('crumb','Asisten AI')
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.'); @endphp
<div class="page-heading"><div><div class="eyebrow">ASISTEN AI</div><h1>Temuan &amp; saran harga</h1><p>Pemeriksaan otomatis dengan aturan tetap pada data usaha ini. Temuan hanya penanda "perlu dicek", bukan bukti kecurangan. Tidak ada data yang diubah dari halaman ini.</p></div>
    <a class="btn btn-secondary" href="{{ route('ai.index') }}">Kembali</a></div>
<form method="get" class="card form-card" style="display:flex;gap:12px;flex-wrap:wrap;align-items:end">
    <label>Dari<input type="date" name="from" value="{{ $from }}"></label>
    <label>Sampai<input type="date" name="to" value="{{ $to }}"></label>
    <label>Diskon dianggap besar mulai (%)<input type="number" name="discount" min="5" max="100" value="{{ $discount }}"></label>
    <label>Target margin untuk saran harga (%)<input type="number" name="margin" min="1" max="80" value="{{ $margin }}"></label>
    <button class="btn btn-secondary">Periksa</button>
</form>
<div class="card section-card"><div class="section-title"><h2>Perlu dicek ({{ count($findings) }})</h2></div>
@forelse($findings as $finding)
    <div style="padding:10px 0;border-top:1px solid var(--line, #e5e7eb)">
        <div><span class="status {{ $finding['severity'] === 'tinggi' ? 'voided' : 'pending' }}">{{ $finding['severity'] === 'tinggi' ? 'Prioritas' : 'Cek' }}</span> <b>{{ $finding['title'] }}</b></div>
        <div class="muted">{{ $finding['detail'] }} <a href="{{ $finding['url'] }}">Lihat datanya</a></div>
    </div>
@empty
    <p class="muted">Tidak ada temuan pada periode dan batas ini.</p>
@endforelse
</div>
<div class="card section-card"><div class="section-title"><h2>Saran harga ({{ count($prices['suggestions']) }})</h2></div>
@if(count($prices['suggestions']))
    <div class="table-wrap"><table><thead><tr><th>PRODUK</th><th class="text-right">HARGA</th><th class="text-right">MODAL</th><th class="text-right">MARGIN</th><th class="text-right">SARAN HARGA</th><th class="text-right">TERJUAL 30 HARI</th><th></th></tr></thead><tbody>
    @foreach($prices['suggestions'] as $row)
        <tr><td class="td-main">{{ $row['name'] }} @if($row['below_cost'])<span class="status voided">Di bawah modal</span>@endif<div class="muted">Modal dari {{ $row['cost_source'] }}</div></td>
            <td class="text-right">{{ $rp($row['price']) }}</td><td class="text-right">{{ $rp($row['cost']) }}</td><td class="text-right">{{ $row['margin_percent'] }}%</td>
            <td class="text-right"><b>{{ $rp($row['suggested_price']) }}</b>@if($row['units_sold'] > 0)<div class="muted">+{{ $rp($row['extra_profit_if_same_volume']) }} bila volume tetap</div>@endif</td>
            <td class="text-right">{{ rtrim(rtrim(number_format($row['units_sold'], 2, ',', '.'), '0'), ',') }}</td><td><a class="btn btn-secondary" href="{{ $row['url'] }}">Ubah harga</a></td></tr>
    @endforeach
    </tbody></table></div>
    <p class="muted">Saran = modal terbaru dibagi (1 - target margin), dibulatkan ke atas. Kenaikan harga bisa menurunkan penjualan, jadi angka tambahan untung hanya perkiraan. Harga baru berlaku setelah Anda mengubahnya sendiri di halaman produk.</p>
@else
    <p class="muted">Semua produk bermodal sudah memenuhi target margin.</p>
@endif
@if(count($prices['missing_cost']))
    <p class="muted" style="margin-top:12px">Modal belum diisi (margin tidak bisa dihitung): @foreach($prices['missing_cost'] as $row)<a href="{{ route('products.edit', $row['product_id']) }}">{{ $row['name'] }}</a>{{ ! $loop->last ? ', ' : '' }}@endforeach</p>
@endif
</div>
@endsection
