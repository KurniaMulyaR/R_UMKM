@extends('layouts.platform')
@section('title',$campaign->title)
@section('content')
<div class="page-heading"><div><div class="eyebrow">CAMPAIGN SOROTAN</div><h1>{{ $campaign->title }}</h1><p>{{ $campaign->theme }} · periode {{ $campaign->period }} · status {{ $campaign->status }}@if($campaign->channel) · {{ $campaign->channel }}@endif</p></div>
    <div style="display:flex;gap:8px"><form method="post" action="{{ route('platform.spotlight.campaigns.publish', $campaign->id) }}">@csrf<button class="btn btn-primary">Terbitkan yang sudah disetujui</button></form>
    <form method="post" action="{{ route('platform.spotlight.campaigns.close', $campaign->id) }}">@csrf<button class="btn btn-secondary">Tutup campaign</button></form></div></div>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>TOKO</th><th>STATUS</th><th>MATERI</th></tr></thead><tbody>
@foreach($entries as $e)<tr><td>{{ $e->tenant_name }}</td><td>{{ $e->status }}</td><td style="white-space:pre-line">{{ $e->caption }}</td></tr>@endforeach</tbody></table></div></div>
@endsection
