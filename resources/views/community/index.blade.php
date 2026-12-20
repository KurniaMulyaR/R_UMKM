@extends('layouts.app')
@section('title','Komunitas')
@section('crumb','Komunitas')
@section('content')
<div class="page-heading"><div><div class="eyebrow">KOMUNITAS</div><h1>Komunitas pengguna</h1>
    <p>Tanya dan berbagi ilmu sesama pengguna R Kasir. Poin Anda: <b>{{ $myPoints }}</b>@foreach($myBadges as $badge) · <span class="badge ok">{{ $badge }}</span>@endforeach</p></div></div>
@include('community._nav')
@foreach($announcements as $a)<div class="card" style="padding:12px;margin-bottom:10px;border-left:4px solid #0f7a55"><b>{{ $a->title }}</b><div style="white-space:pre-line">{{ \Illuminate\Support\Str::limit($a->body, 240) }}</div></div>@endforeach
<form method="get" class="card form-card" style="margin-bottom:14px"><div class="form-grid">
    <label>Cari<input name="q" value="{{ $search }}" placeholder="Kata kunci"></label>
    <label>Kategori<select name="kategori"><option value="">Semua</option>@foreach($categories as $k => $l)<option value="{{ $k }}" @selected($category === $k)>{{ $l }}</option>@endforeach</select></label>
    <label>Jenis<select name="jenis"><option value="">Semua</option>@foreach($kinds as $k => $l)<option value="{{ $k }}" @selected($kind === $k)>{{ $l }}</option>@endforeach</select></label>
</div><div class="form-actions"><button class="btn btn-secondary">Terapkan</button></div></form>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>TULISAN</th><th>KATEGORI</th><th>BALASAN</th><th>TERAKHIR</th></tr></thead><tbody>
@forelse($posts as $p)
<tr><td>@if($p->is_pinned)📌 @endif<a href="{{ route('community.show', $p->id) }}"><b>{{ $p->title }}</b></a><br><small>{{ $kinds[$p->kind] ?? '' }} · {{ $p->author_name }}, {{ $p->business_name }}
    @if($p->best_reply_id) · <span class="badge ok">Terjawab</span>@endif
    @if($p->kind === 'feature') · {{ $p->vote_count }} suara @if($p->feature_status) · {{ $featureStates[$p->feature_status] ?? '' }}@endif @endif
    @if($p->status === 'locked') · Dikunci @endif</small></td>
<td>{{ $categories[$p->category] ?? $p->category }}</td><td>{{ $p->reply_count }}</td><td>{{ \Illuminate\Support\Carbon::parse($p->last_activity_at)->diffForHumans() }}</td></tr>
@empty<tr><td colspan="4">Belum ada tulisan. Jadilah yang pertama bertanya.</td></tr>@endforelse
</tbody></table></div></div>
<div style="margin-top:12px">{{ $posts->links() }}</div>
@endsection
