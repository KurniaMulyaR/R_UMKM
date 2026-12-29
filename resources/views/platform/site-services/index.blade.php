@extends('layouts.platform')
@section('title','Layanan SEO & domain')
@section('content')
<div class="page-heading"><div><div class="eyebrow">PANEL MASTER</div><h1>Layanan SEO &amp; domain</h1><p>Permintaan beli domain dan bantuan SEO dari usaha.</p></div>
    <form method="get"><select name="status" onchange="this.form.submit()">@foreach(['active' => 'Perlu ditangani', 'all' => 'Semua'] + $statuses as $k => $l)<option value="{{ $k }}" @selected($status === $k)>{{ $l }}</option>@endforeach</select></form></div>
<div class="card section-card"><div class="table-wrap"><table>
    <thead><tr><th>LAYANAN</th><th>USAHA</th><th>STATUS</th><th>HARGA</th><th>DIMINTA</th></tr></thead><tbody>
    @forelse($items as $i)<tr><td><a class="td-main" href="{{ route('platform.tickets.site-services.show', $i->id) }}">{{ $types[$i->type] ?? $i->type }}</a></td><td>{{ $i->tenant_name }}</td><td>{{ $statuses[$i->status] ?? $i->status }}</td>
        <td>{{ $i->quoted_price !== null ? 'Rp '.number_format($i->quoted_price, 0, ',', '.') : '-' }}</td><td>{{ \Illuminate\Support\Carbon::parse($i->created_at)->format('d M Y H:i') }}</td></tr>
    @empty<tr><td colspan="5"><div class="empty-state"><b>Tidak ada permintaan</b></div></td></tr>@endforelse
    </tbody></table></div></div>
<div style="margin-top:16px">{{ $items->links() }}</div>
@endsection
