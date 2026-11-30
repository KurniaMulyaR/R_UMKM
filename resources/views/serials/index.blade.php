@extends('layouts.app')
@section('title','Nomor seri & garansi')
@section('crumb','Nomor seri & garansi')
@section('content')
@php $isManager = in_array($currentRole->key ?? '', ['owner', 'manager'], true); @endphp
<div class="page-heading"><div><div class="eyebrow">DATA USAHA</div><h1>Nomor seri & garansi</h1><p>Lacak unit per nomor seri, masa garansi otomatis, dan klaim servis.@if($openClaims) <b>{{ $openClaims }} klaim garansi belum selesai.</b>@endif</p></div>
    @if($isManager)<button class="btn btn-primary" type="button" onclick="document.querySelector('#serial-form').classList.toggle('open')">Daftarkan nomor seri</button>@endif</div>
@if($isManager)
<div id="serial-form" class="card form-card product-form">
    <h2>Daftarkan nomor seri</h2>
    @if($trackedVariants->isEmpty())<p>Belum ada produk berseri. Aktifkan "Lacak nomor seri" untuk produk di tabel pengaturan di bawah dulu.</p>
    @else
    <form method="post" action="{{ route('serials.store') }}">@csrf
        <div class="form-grid">
            <label>Produk<select name="variant_id" required>@foreach($trackedVariants as $v)<option value="{{ $v->id }}">{{ $v->product_name }}@if($v->variant_name && $v->variant_name !== 'Default') — {{ $v->variant_name }}@endif</option>@endforeach</select></label>
            <label>Catatan <span class="optional">opsional</span><input name="notes" maxlength="500" placeholder="Mis. batch pembelian"></label>
        </div>
        <label>Nomor seri (satu per baris)<textarea name="serials" rows="5" required>{{ old('serials') }}</textarea></label>
        <p class="optional">Mendaftarkan nomor seri tidak menambah stok. Stok tetap masuk lewat pembelian atau stok awal.</p>
        <div class="form-actions"><button class="btn btn-primary">Simpan</button></div>
    </form>
    @endif
</div>
@endif
<form class="card form-card" method="get" style="margin-bottom:16px"><div class="form-grid">
    <label>Cari<input name="q" value="{{ $q }}" placeholder="Nomor seri atau nama produk"></label>
    <label>Status<select name="status"><option value="">Semua</option>@foreach($statuses as $k => $l)<option value="{{ $k }}" @selected($status === $k)>{{ $l }}</option>@endforeach</select></label>
</div><div class="form-actions"><button class="btn btn-primary">Cari</button></div></form>
<div class="card section-card"><div class="table-wrap"><table>
    <thead><tr><th>NOMOR SERI</th><th>PRODUK</th><th>STATUS</th><th>PEMBELI</th><th>GARANSI SAMPAI</th></tr></thead><tbody>
    @forelse($serials as $s)
        <tr><td><a class="td-main" href="{{ route('serials.show', $s->id) }}">{{ $s->serial_number }}</a></td>
            <td>{{ $s->product_name }}@if($s->variant_name && $s->variant_name !== 'Default')<span class="td-sub">{{ $s->variant_name }}</span>@endif</td>
            <td><span class="status {{ $s->status === 'in_stock' ? '' : ($s->status === 'sold' ? 'pending' : 'voided') }}">{{ $statuses[$s->status] ?? $s->status }}</span></td>
            <td>{{ $s->customer_name ?: ($s->status === 'sold' ? 'Pelanggan umum' : '-') }}</td>
            <td>{{ $s->warranty_until ? \Illuminate\Support\Carbon::parse($s->warranty_until)->format('d M Y') : '-' }}</td></tr>
    @empty
        <tr><td colspan="5"><div class="empty-state"><div class="empty-icon">#</div><b>Belum ada nomor seri</b><span>Aktifkan pelacakan pada produk, lalu daftarkan nomor serinya.</span></div></td></tr>
    @endforelse
    </tbody></table></div></div>
<div style="margin-top:16px">{{ $serials->links() }}</div>
@if($isManager)
<div class="card section-card" style="margin-top:24px"><div class="table-wrap"><table>
    <thead><tr><th>PENGATURAN PRODUK: LACAK NOMOR SERI &amp; GARANSI (BULAN)</th></tr></thead><tbody>
    @foreach($products as $p)
        <tr><td><form method="post" action="{{ route('serials.product', $p->id) }}" style="display:flex;align-items:center;gap:14px;flex-wrap:wrap">@csrf
            <b style="min-width:200px">{{ $p->name }}</b>
            <label style="display:flex;align-items:center;gap:6px"><input type="checkbox" name="track_serial" value="1" @checked($p->track_serial)> Lacak nomor seri</label>
            <label style="display:flex;align-items:center;gap:6px">Garansi <input type="number" name="warranty_months" min="0" max="120" value="{{ $p->warranty_months }}" style="width:80px"> bulan</label>
            <button class="btn btn-secondary">Simpan</button></form></td></tr>
    @endforeach
    </tbody></table></div></div>
@endif
@endsection
