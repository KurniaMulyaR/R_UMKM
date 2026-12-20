@extends('layouts.app')
@section('title',$campaign->name)
@section('crumb')<a href="{{ route('ads.index') }}">Iklan Meta</a> <span>/</span> {{ $campaign->name }}@endsection
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.'); $statuses = \App\Support\AdPlanner::STATUSES;
  $next = ['draft' => [['ready', 'Tandai siap tayang']], 'ready' => [['running', 'Tandai sudah tayang'], ['stopped', 'Batalkan']], 'running' => [['paused', 'Jeda'], ['stopped', 'Hentikan']], 'paused' => [['running', 'Lanjutkan'], ['stopped', 'Hentikan']], 'stopped' => []][$campaign->status]; @endphp
<div class="page-heading"><div><div class="eyebrow">IKLAN META · {{ $statuses[$campaign->status] }}</div><h1>{{ $campaign->name }}</h1><p>{{ \App\Support\AdPlanner::OBJECTIVES[$campaign->objective] }} · {{ \Illuminate\Support\Carbon::parse($campaign->starts_on)->format('d M') }} – {{ \Illuminate\Support\Carbon::parse($campaign->ends_on)->format('d M Y') }} · kode pelacak <b>{{ $campaign->tracking_code }}</b></p></div></div>
@if(session('success'))<div class="alert success">{{ session('success') }}</div>@endif
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<div class="card form-card"><h2>Status</h2><div style="display:flex;gap:8px;flex-wrap:wrap;align-items:end">
@foreach($next as [$status, $label])<form method="post" action="{{ route('ads.status', $campaign->id) }}" style="display:flex;gap:6px;align-items:end">@csrf @method('PATCH')<input type="hidden" name="status" value="{{ $status }}">@if($status === 'running' && $campaign->status === 'ready')<input name="meta_campaign_ref" maxlength="80" placeholder="ID kampanye Meta (opsional)">@endif<button class="btn btn-secondary">{{ $label }}</button></form>@endforeach
@if($campaign->status === 'draft')<form method="post" action="{{ route('ads.destroy', $campaign->id) }}">@csrf @method('DELETE')<button class="btn btn-secondary">Hapus rencana</button></form>@endif</div></div>

<div class="card form-card" style="margin-top:12px"><h2>Materi dan pengaturan untuk Ads Manager</h2>
<p><b>Judul:</b> {{ $campaign->headline }}</p><p><b>Teks iklan:</b> {{ $campaign->creative_text }}</p>
<p><b>Anggaran:</b> {{ $rp($campaign->daily_budget) }} per hari · <b>Target:</b> {{ $campaign->target_area ?: 'Sesuai area toko' }}, usia {{ $campaign->age_min }}–{{ $campaign->age_max }}@if($campaign->interests), minat {{ $campaign->interests }}@endif</p>
@if($whatsappLink)<p><b>Tautan WhatsApp berkode:</b><br><input readonly onclick="this.select()" value="{{ $whatsappLink }}" style="width:100%"><span class="muted">Pakai sebagai tujuan iklan Click-to-WhatsApp. Kode {{ $campaign->tracking_code }} ada di pesan pertama pembeli sehingga chat dari iklan ini bisa dihitung di Kotak Masuk.</span></p>@else<p class="muted">Isi nomor telepon toko di Pengaturan agar tautan WhatsApp berkode tersedia.</p>@endif
<p><a class="btn btn-primary" target="_blank" rel="noopener" href="{{ $adsManagerUrl }}">Buka Meta Ads Manager</a></p>
<p class="muted">Perkiraan kasar ({{ $estimate['days'] }} hari, total {{ $rp($estimate['total']) }}): menjangkau sekitar {{ number_format($estimate['reach'][0], 0, ',', '.') }}–{{ number_format($estimate['reach'][1], 0, ',', '.') }} orang dan {{ number_format($estimate['results'][0], 0, ',', '.') }}–{{ number_format($estimate['results'][1], 0, ',', '.') }} {{ $campaign->objective === 'visit' ? 'kunjungan' : 'chat atau pesanan' }}. Ini asumsi umum, bukan janji Meta; hasil nyata bergantung pada area, foto, dan musim.</p></div>

<div class="card form-card" style="margin-top:12px"><h2>Hasil</h2>
<div style="display:grid;grid-template-columns:repeat(4,1fr);gap:10px"><div><span class="muted">Biaya tercatat</span><br><b>{{ $rp($spend) }}</b></div><div><span class="muted">Chat dari iklan</span><br><b>{{ $chats }}</b></div><div><span class="muted">Penjualan dengan voucher {{ $campaign->voucher_code ?: '-' }}</span><br><b>{{ $rp($attributed) }}</b></div><div><span class="muted">Omzet toko periode ini</span><br><b>{{ $rp($periodSales) }}</b><br><span class="muted">sebelumnya {{ $rp($previousSales) }}</span></div></div>
<p style="margin-top:10px"><b>Saran:</b> {{ $advice }}</p></div>

<div class="card form-card" style="margin-top:12px"><h2>Catat biaya dari Ads Manager</h2>
<form method="post" action="{{ route('ads.spend.store', $campaign->id) }}" class="form-grid" style="grid-template-columns:repeat(5,1fr);align-items:end">@csrf
<label>Tanggal<input type="date" name="spend_date" required value="{{ now()->toDateString() }}"></label><label>Biaya (Rp)<input type="number" name="amount" min="0" step="1" required></label><label>Tayangan<input type="number" name="impressions" min="0"></label><label>Klik<input type="number" name="clicks" min="0"></label><label>Hasil<input type="number" name="results" min="0"></label>
<div class="form-actions"><button class="btn btn-primary">Simpan</button></div></form>
<form method="post" action="{{ route('ads.spend.import', $campaign->id) }}" enctype="multipart/form-data" style="display:flex;gap:10px;align-items:end;margin-top:10px">@csrf<label>Atau impor CSV ekspor Ads Manager<input type="file" name="file" accept=".csv,.txt" required></label><button class="btn btn-secondary">Impor</button></form></div>
<div class="card section-card" style="margin-top:12px"><div class="table-wrap"><table><thead><tr><th>TANGGAL</th><th class="text-right">BIAYA</th><th class="text-right">TAYANGAN</th><th class="text-right">KLIK</th><th class="text-right">HASIL</th></tr></thead><tbody>
@forelse($entries as $entry)<tr><td>{{ \Illuminate\Support\Carbon::parse($entry->spend_date)->format('d M Y') }}</td><td class="text-right">{{ $rp($entry->amount) }}</td><td class="text-right">{{ $entry->impressions }}</td><td class="text-right">{{ $entry->clicks }}</td><td class="text-right">{{ $entry->results }}</td></tr>@empty<tr><td colspan="5" class="muted">Belum ada biaya tercatat.</td></tr>@endforelse</tbody></table></div></div>
@endsection
