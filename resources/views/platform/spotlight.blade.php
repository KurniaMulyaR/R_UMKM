@extends('layouts.platform')
@section('title','Sorotan UMKM Terbaik')
@section('content')
<div class="page-heading"><div><div class="eyebrow">PANEL MASTER</div><h1>Sorotan UMKM Terbaik</h1><p>{{ $consentCount }} toko memberi izin ikut. Penilaian per jenis usaha dan kelas ukuran; tidak ada data toko dipublikasikan tanpa persetujuan per campaign.</p></div></div>
<div class="card form-card" style="margin-bottom:20px"><form method="post" action="{{ route('platform.spotlight.run') }}" style="display:flex;gap:8px;align-items:end">@csrf
    <label>Periode<input name="period" value="{{ $period }}" pattern="\d{4}-\d{2}" required></label><button class="btn btn-primary">Jalankan penilaian</button>
    <a class="btn btn-secondary" href="{{ route('platform.spotlight', ['period' => $period]) }}">Lihat periode</a></form></div>

<form method="post" action="{{ route('platform.spotlight.campaigns.store') }}">@csrf<input type="hidden" name="period" value="{{ $period }}">
<div class="card section-card" style="margin-bottom:20px"><h2>Penilaian {{ $period }}</h2><div class="table-wrap"><table><thead><tr><th>PILIH</th><th>TOKO</th><th>JENIS / KELAS</th><th>SKOR</th><th>PERINGKAT</th><th>STATUS</th><th>TINJAUAN</th></tr></thead><tbody>
@forelse($assessments as $a)
<tr><td>@if(in_array($a->status, ['candidate','approved']))<input type="checkbox" name="assessments[]" value="{{ $a->id }}">@endif</td><td>{{ $a->tenant_name }}</td><td>{{ $niches[$a->niche]['label'] ?? $a->niche }} / {{ $a->size_class }}</td>
<td>{{ $a->score }}<br><small>tumbuh {{ $a->growth_percent ?? '-' }}% · {{ $a->sales_count }} trx</small></td><td>{{ $a->rank_in_group ?? '-' }}</td>
<td>{{ $a->status }}@if($a->reason)<br><small>{{ $a->reason }}</small>@endif @foreach(json_decode($a->flags, true) ?: [] as $f)<br><small>⚠ {{ $flagLabels[$f] ?? $f }}</small>@endforeach</td>
<td>@if(in_array($a->status, ['flagged','candidate','approved','rejected']))<details><summary class="btn btn-secondary">Tinjau</summary>
    <div style="display:flex;gap:6px;flex-wrap:wrap" id="r-{{ $a->id }}"><input form="rv-{{ $a->id }}" name="note" placeholder="Catatan" required minlength="5"><button form="rv-{{ $a->id }}" class="btn btn-secondary" name="decision" value="approved">Setujui</button><button form="rv-{{ $a->id }}" class="btn btn-secondary" name="decision" value="rejected">Tolak</button></div></details>@endif @if($a->review_note)<br><small>{{ $a->review_note }}</small>@endif</td></tr>
@empty<tr><td colspan="7">Belum ada penilaian untuk periode ini.</td></tr>@endforelse</tbody></table></div></div>
<div class="card form-card" style="margin-bottom:20px"><h2>Buat campaign dari toko terpilih</h2><div class="form-grid">
    <label>Judul<input name="title" required maxlength="120" placeholder="Toko Pilihan Desember"></label><label>Tema<input name="theme" required maxlength="120" placeholder="Toko Pilihan Bulan Ini"></label>
    <label>Saluran <span class="optional">opsional</span><input name="channel" maxlength="160" placeholder="Halaman Toko Pilihan, Instagram R Tech"></label></div>
    <div class="form-actions"><button class="btn btn-primary">Undang toko yang dicentang</button></div></div></form>
@foreach($assessments as $a)@if(in_array($a->status, ['flagged','candidate','approved','rejected']))<form id="rv-{{ $a->id }}" method="post" action="{{ route('platform.spotlight.review', $a->id) }}">@csrf</form>@endif @endforeach

<div class="card section-card" style="margin-bottom:20px"><h2>Keberatan terbuka ({{ $objections->count() }})</h2>
@forelse($objections as $o)<div style="padding:10px;border-bottom:1px solid #eee"><b>{{ $o->tenant_name }}</b>: {{ $o->message }}@if($o->recheck_result)<br><small>{{ $o->recheck_result }}</small>@endif<form method="post" action="{{ route('platform.spotlight.objection', $o->id) }}" style="display:flex;gap:6px;margin-top:6px">@csrf<input name="response" required minlength="5" placeholder="Jawaban"><button class="btn btn-secondary">Kirim</button></form></div>@empty<p>Tidak ada.</p>@endforelse</div>
<div class="card section-card"><h2>Campaign</h2>@forelse($campaigns as $c)<p><a href="{{ route('platform.spotlight.campaign', $c->id) }}">{{ $c->title }}</a> · {{ $c->period }} · {{ $c->status }}</p>@empty<p>Belum ada.</p>@endforelse</div>
@endsection
