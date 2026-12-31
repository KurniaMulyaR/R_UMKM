@extends('layouts.platform')
@section('title',$campaign->title)
@section('content')
<div class="page-heading"><div><div class="eyebrow">CAMPAIGN SOROTAN</div><h1>{{ $campaign->title }}</h1><p>{{ $campaign->theme }} · periode {{ $campaign->period }} · status {{ $campaign->status }}@if($campaign->channel) · {{ $campaign->channel }}@endif</p></div>
    <div style="display:flex;gap:8px"><form method="post" action="{{ route('platform.spotlight.campaigns.publish', $campaign->id) }}">@csrf<button class="btn btn-primary">Terbitkan yang sudah disetujui</button></form>
    @if($campaign->status === 'published' && ! $campaign->announced_at)<form method="post" action="{{ route('platform.spotlight.campaigns.announce', $campaign->id) }}">@csrf<button class="btn btn-secondary">Kirim buletin ke komunitas</button></form>@endif
    <form method="post" action="{{ route('platform.spotlight.campaigns.close', $campaign->id) }}">@csrf<button class="btn btn-secondary">Tutup campaign</button></form></div></div>
@if($errors->any())<div class="alert error">{{ $errors->first() }}</div>@endif
<p>Total biaya hadiah: <b>Rp {{ number_format($rewardCost, 0, ',', '.') }}</b>@if($campaign->announced_at) · buletin terkirim @endif</p>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>TOKO</th><th>STATUS</th><th>MATERI</th><th>POSTER & HADIAH</th></tr></thead><tbody>
@foreach($entries as $e)<tr><td>{{ $e->tenant_name }}</td><td>{{ $e->status }}</td><td style="white-space:pre-line">{{ $e->caption }}<br><small>sumber: {{ $e->material_source === 'ai' ? 'AI dari data yang disetujui' : 'templat' }}</small></td>
    <td>@if(! in_array($e->status, ['declined', 'withdrawn'], true))<a href="{{ route('platform.spotlight.poster', $e->id) }}" target="_blank" rel="noopener">Poster</a>@endif
    @foreach($rewards[$e->id] ?? [] as $r)<div><small>{{ $rewardKinds[$r->kind] ?? $r->kind }}: {{ $r->description }} · Rp {{ number_format($r->cost_idr, 0, ',', '.') }} · {{ $r->status }}</small>
        @if($r->status === 'granted')<form method="post" action="{{ route('platform.spotlight.rewards.update', $r->id) }}" style="display:inline">@csrf<button class="btn btn-secondary" name="status" value="redeemed">Dipakai</button><button class="btn btn-secondary" name="status" value="cancelled">Batal</button></form>@endif</div>@endforeach
    @if(in_array($e->status, ['approved', 'published'], true))<form method="post" action="{{ route('platform.spotlight.rewards.store', $e->id) }}" style="display:grid;gap:4px;margin-top:6px">@csrf
        <select name="kind">@foreach($rewardKinds as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select><input name="description" placeholder="Rincian hadiah" required minlength="5" maxlength="200"><input type="number" name="cost_idr" min="0" step="1000" placeholder="Biaya bagi R Tech (Rp)" required><button class="btn btn-secondary">Catat hadiah</button></form>@endif</td></tr>@endforeach</tbody></table></div></div>
@endsection
