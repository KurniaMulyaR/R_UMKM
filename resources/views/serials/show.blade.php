@extends('layouts.app')
@section('title', $serial->serial_number)
@section('crumb','Nomor seri & garansi')
@section('content')
@php $isManager = in_array($currentRole->key ?? '', ['owner', 'manager'], true); @endphp
<div class="page-heading"><div><div class="eyebrow">NOMOR SERI</div><h1>{{ $serial->serial_number }}</h1><p>{{ $serial->product_name }}@if($serial->variant_name && $serial->variant_name !== 'Default') — {{ $serial->variant_name }}@endif</p></div>
    <a class="btn btn-secondary" href="{{ route('serials.index') }}">Kembali</a></div>
<div class="platform-kpis">
    <div class="card"><small>Status</small><b style="font-size:18px">{{ $statuses[$serial->status] ?? $serial->status }}</b></div>
    <div class="card"><small>Pembeli</small><b style="font-size:18px">{{ $serial->customer_name ?: ($serial->sold_at ? 'Pelanggan umum' : '-') }}</b>@if($serial->customer_phone)<small>{{ $serial->customer_phone }}</small>@endif</div>
    <div class="card"><small>Terjual</small><b style="font-size:18px">{{ $serial->sold_at ? \Illuminate\Support\Carbon::parse($serial->sold_at)->format('d M Y') : '-' }}</b>@if($serial->sale_number)<small><a href="{{ route('sales.show', $serial->sale_id) }}">{{ $serial->sale_number }}</a></small>@endif</div>
    <div class="card"><small>Garansi sampai</small><b style="font-size:18px">{{ $serial->warranty_until ? \Illuminate\Support\Carbon::parse($serial->warranty_until)->format('d M Y') : 'Tanpa garansi' }}</b>
        @if($serial->warranty_until)<small>{{ $warrantyActive ? 'Masih berlaku' : 'Sudah habis' }}</small>@endif</div>
</div>
@if($isManager)
<div class="platform-two">
    @if($serial->sold_at)
    <div class="card form-card"><h2>Klaim garansi</h2>
        <form method="post" action="{{ route('serials.claims.store', $serial->id) }}">@csrf
            <label>Keluhan<textarea name="issue" rows="3" required maxlength="2000"></textarea></label>
            <div class="form-actions"><button class="btn btn-primary">Catat klaim</button></div></form></div>
    @endif
    <div class="card form-card"><h2>Ubah status unit</h2>
        <form method="post" action="{{ route('serials.status', $serial->id) }}">@csrf
            <div class="form-grid"><label>Status<select name="status"><option value="in_stock">Kembalikan ke stok</option><option value="defective">Tandai rusak</option></select></label>
                <label>Alasan<input name="reason" required maxlength="500"></label></div>
            <p class="optional">Mengembalikan ke stok menghapus data pembeli dan garansi unit ini. Stok produk tidak berubah otomatis; gunakan retur atau opname.</p>
            <div class="form-actions"><button class="btn btn-secondary">Simpan</button></div></form></div>
</div>
@endif
<div class="card section-card"><div class="table-wrap"><table>
    <thead><tr><th>TANGGAL</th><th>KELUHAN</th><th>GARANSI</th><th>STATUS</th><th>PENYELESAIAN</th></tr></thead><tbody>
    @forelse($claims as $c)
        <tr><td>{{ \Illuminate\Support\Carbon::parse($c->claimed_on)->format('d M Y') }}</td><td>{{ $c->issue }}</td><td>{{ $c->in_warranty ? 'Dalam garansi' : 'Di luar garansi' }}</td>
            <td>@if($isManager)<form method="post" action="{{ route('serials.claims.update', $c->id) }}" style="display:flex;gap:6px">@csrf
                <select name="status">@foreach($claimStatuses as $k => $l)<option value="{{ $k }}" @selected($c->status === $k)>{{ $l }}</option>@endforeach</select>
                <input name="resolution" value="{{ $c->resolution }}" placeholder="Hasil / catatan" maxlength="2000"><button class="btn btn-secondary">Simpan</button></form>
                @else{{ $claimStatuses[$c->status] ?? $c->status }}@endif</td>
            <td>{{ $c->resolution ?: '-' }}</td></tr>
    @empty<tr><td colspan="5"><div class="empty-state"><b>Belum ada klaim garansi</b></div></td></tr>@endforelse
    </tbody></table></div></div>
@endsection
