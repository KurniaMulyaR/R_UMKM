@extends('layouts.platform')
@section('title', 'Log integrasi')
@section('content')
<div class="page-heading"><div><div class="eyebrow">KESEHATAN</div><h1>Log integrasi</h1><p>Hanya metadata (penyedia, jalur, status, durasi). Isi permintaan, header, dan token tidak disimpan. Disimpan 30 hari.</p></div></div>
<div class="card section-card"><h2>24 jam terakhir</h2><div class="table-wrap"><table><thead><tr><th>PENYEDIA</th><th>ARAH</th><th>PANGGILAN</th><th>GAGAL</th><th>RATA-RATA (ms)</th></tr></thead><tbody>
@forelse($summary as $s)<tr><td>{{ $providers[$s->provider] ?? $s->provider }}</td><td>{{ $s->direction === 'in' ? 'Masuk (webhook)' : 'Keluar (API)' }}</td><td>{{ $s->total }}</td><td>{{ $s->failed }}</td><td>{{ (int) $s->avg_ms }}</td></tr>@empty<tr><td colspan="5">Belum ada panggilan tercatat.</td></tr>@endforelse</tbody></table></div></div>
<form method="get" class="form-card" style="display:flex;gap:8px;align-items:end"><label>Penyedia<select name="provider"><option value="">Semua</option>@foreach($providers as $k => $l)<option value="{{ $k }}" @selected($provider === $k)>{{ $l }}</option>@endforeach</select></label>
<label style="flex-direction:row;gap:6px;align-items:center"><input type="checkbox" name="failed" value="1" @checked($onlyFailed)> Hanya yang gagal</label><button class="btn btn-secondary">Saring</button></form>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>WAKTU</th><th>PENYEDIA</th><th>ARAH</th><th>JALUR</th><th>STATUS</th><th>MS</th><th>TOKO</th><th>GALAT</th></tr></thead><tbody>
@forelse($logs as $l)<tr><td>{{ $l->created_at }}</td><td>{{ $providers[$l->provider] ?? $l->provider }}</td><td>{{ $l->direction === 'in' ? 'masuk' : 'keluar' }}</td><td>{{ $l->endpoint }}</td><td>{{ $l->status_code ?? '—' }} {{ $l->ok ? '' : '✗' }}</td><td>{{ $l->duration_ms }}</td><td>{{ $l->tenant_name ?? '—' }}</td><td>{{ $l->error }}</td></tr>@empty<tr><td colspan="8">Tidak ada data.</td></tr>@endforelse</tbody></table></div></div>
@endsection
