@extends('layouts.app')
@section('title','Iklan Meta')
@section('crumb','Iklan Meta')
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.'); $statuses = \App\Support\AdPlanner::STATUSES; @endphp
<div class="page-heading"><div><div class="eyebrow">PROMOSI</div><h1>Iklan Facebook &amp; Instagram</h1><p>Siapkan iklan dalam tiga langkah, pasang di Meta Ads Manager, lalu catat biayanya di sini untuk melihat biaya iklan dibanding penjualan. Biaya iklan dibayar langsung ke Meta.</p></div><a class="btn btn-primary" href="{{ route('ads.create') }}">Siapkan iklan</a></div>
@if(session('success'))<div class="alert success">{{ session('success') }}</div>@endif
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>IKLAN</th><th>TUJUAN</th><th>STATUS</th><th>PERIODE</th><th class="text-right">ANGGARAN/HARI</th><th class="text-right">BIAYA TERCATAT</th><th></th></tr></thead><tbody>
@forelse($campaigns as $campaign)<tr><td>{{ $campaign->name }}<br><span class="muted">{{ $campaign->tracking_code }}</span></td><td>{{ \App\Support\AdPlanner::OBJECTIVES[$campaign->objective] }}</td><td>{{ $statuses[$campaign->status] }}</td><td>{{ \Illuminate\Support\Carbon::parse($campaign->starts_on)->format('d M') }} – {{ \Illuminate\Support\Carbon::parse($campaign->ends_on)->format('d M Y') }}</td><td class="text-right">{{ $rp($campaign->daily_budget) }}</td><td class="text-right">{{ $rp($campaign->spend) }}</td><td><a class="btn btn-secondary" href="{{ route('ads.show', $campaign->id) }}">Buka</a></td></tr>
@empty<tr><td colspan="7" class="muted">Belum ada iklan. Mulai dengan "Siapkan iklan".</td></tr>@endforelse</tbody></table></div></div>
@endsection
