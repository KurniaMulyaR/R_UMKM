@extends('layouts.platform')
@section('title','Laporan abuse')
@section('content')
<div class="page-heading"><div><div class="eyebrow">PANEL MASTER</div><h1>Laporan abuse halaman toko</h1><p>Laporan dari pengunjung halaman toko publik.</p></div>
    <form method="get"><select name="status" onchange="this.form.submit()">@foreach(['all' => 'Semua'] + $statuses as $k => $l)<option value="{{ $k }}" @selected($status === $k)>{{ $l }}</option>@endforeach</select></form></div>
<div class="card section-card"><div class="table-wrap"><table>
    <thead><tr><th>TOKO</th><th>ALASAN</th><th>KETERANGAN</th><th>MASUK</th><th>TINDAKAN</th></tr></thead><tbody>
    @forelse($items as $i)<tr><td><a class="td-main" href="{{ route('platform.tenants.show', $i->tenant_id) }}">{{ $i->tenant_name }}</a><br><small>{{ $repeat[$i->tenant_id] ?? 1 }} laporan total</small></td>
        <td>{{ $reasons[$i->reason] ?? $i->reason }}</td><td>{{ $i->detail ?: '-' }}@if($i->contact)<br><small>Kontak: {{ $i->contact }}</small>@endif</td>
        <td>{{ \Illuminate\Support\Carbon::parse($i->created_at)->format('d M Y H:i') }}</td>
        <td><form method="post" action="{{ route('platform.tickets.abuse.update', $i->id) }}" style="display:flex;gap:6px;flex-wrap:wrap">@csrf
            <select name="status">@foreach($statuses as $k => $l)<option value="{{ $k }}" @selected($i->status === $k)>{{ $l }}</option>@endforeach</select>
            <input name="admin_note" maxlength="1000" placeholder="Catatan" value="{{ $i->admin_note }}"><button class="btn btn-secondary">Simpan</button></form></td></tr>
    @empty<tr><td colspan="5"><div class="empty-state"><b>Tidak ada laporan</b></div></td></tr>@endforelse
    </tbody></table></div></div>
<div style="margin-top:16px">{{ $items->links() }}</div>
@endsection
