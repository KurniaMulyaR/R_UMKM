@extends('layouts.app')
@section('title','Promo & harga')
@section('crumb','Promo & harga')
@section('content')
<div class="page-heading"><div><div class="eyebrow">DATA USAHA</div><h1>Promo & harga</h1><p>Atur diskon, harga bertingkat, dan beli X gratis Y tanpa mengubah harga satu per satu. Promo otomatis muncul di kasir.</p></div></div>
<div class="card form-card" style="margin-bottom:20px"><h2>Promo baru</h2>@include('promos._form')</div>
<div class="card section-card"><div class="table-wrap"><table>
    <thead><tr><th>PROMO</th><th>ATURAN</th><th>PERIODE</th><th>STATUS</th><th></th></tr></thead><tbody>
    @forelse($promos as $x)
        <tr><td><a class="td-main" href="{{ route('promos.edit', $x->id) }}">{{ $x->name }}</a><span class="td-sub">{{ $types[$x->type] }}{{ $x->is_stackable ? ' · boleh digabung' : '' }}</span></td>
            <td>{{ $x->summary }}</td>
            <td>{{ $x->starts_on || $x->ends_on ? ($x->starts_on ? \Illuminate\Support\Carbon::parse($x->starts_on)->format('d M Y') : 'Sekarang').' – '.($x->ends_on ? \Illuminate\Support\Carbon::parse($x->ends_on)->format('d M Y') : 'Tanpa batas') : 'Tanpa batas' }}</td>
            <td><span class="status {{ $x->state === 'Berlaku' ? '' : 'voided' }}">{{ $x->state }}</span></td>
            <td><form method="post" action="{{ route('promos.toggle', $x->id) }}">@csrf<button class="btn btn-secondary">{{ $x->is_active ? 'Nonaktifkan' : 'Aktifkan' }}</button></form></td></tr>
    @empty
        <tr><td colspan="5"><div class="empty-state"><div class="empty-icon">%</div><b>Belum ada promo</b><span>Buat promo pertama di atas.</span></div></td></tr>
    @endforelse
    </tbody></table></div></div>
@endsection
