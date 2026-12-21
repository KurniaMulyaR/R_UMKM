@extends('layouts.platform')
@section('title','Analitik platform')
@section('content')
<div class="page-heading"><div><div class="eyebrow">PANEL MASTER</div><h1>Analitik platform</h1><p>Angka agregat saja; tidak ada isi transaksi atau data pelanggan toko. Diperbarui tiap 10 menit.</p></div></div>
<div class="platform-kpis">
    <div class="card"><small>Usaha terdaftar</small><b>{{ number_format($data['tenants_total']) }}</b></div>
    <div class="card"><small>Baru 30 hari</small><b>{{ $data['new_30d'] }}</b></div>
    <div class="card"><small>Aktif harian / mingguan / bulanan</small><b>{{ $data['dau'] }} / {{ $data['wau'] }} / {{ $data['mau'] }}</b></div>
    <div class="card"><small>Aktivasi (transaksi pertama dalam 7 hari)</small><b>{{ $data['activation_rate'] === null ? '-' : $data['activation_rate'].'%' }}</b><small>dari {{ $data['activation_base'] }} toko</small></div>
    <div class="card"><small>Churn 30 hari</small><b>{{ $data['churn_rate'] === null ? '-' : $data['churn_rate'].'%' }}</b><small>dari {{ $data['churn_base'] }} toko aktif sebelumnya</small></div>
</div>
<div class="platform-two">
<div class="card section-card"><h2>Pendapatan langganan</h2>
    <p>MRR perkiraan: <b>Rp {{ number_format($data['revenue']['mrr'], 0, ',', '.') }}</b> dari {{ $data['revenue']['paying'] }} toko berbayar.@if(! $data['revenue']['priced']) <span class="optional">Harga paket belum diisi (PRICE_STARTER, PRICE_PRO, PRICE_BUSINESS di .env).</span>@endif</p>
    <p>Naik paket 30 hari: {{ $data['revenue']['upgrades'] }} · Turun paket: {{ $data['revenue']['downgrades'] }} · Paket lewat masa berlaku: {{ $data['revenue']['overdue'] }}</p></div>
<div class="card section-card"><h2>Operasional</h2><ul>
    <li>Gagal sinkron marketplace 7 hari: {{ $data['ops']['marketplace_sync_failed_7d'] }}</li><li>Pembayaran perlu ditinjau: {{ $data['ops']['payments_need_review'] }}</li>
    <li>Domain belum aktif lebih dari 7 hari: {{ $data['ops']['domains_pending_7d'] }}</li><li>Pekerjaan antrean gagal: {{ $data['ops']['failed_jobs'] }}</li>
    <li>Pesan WhatsApp keluar 30 hari (dasar biaya variabel): {{ number_format($data['ops']['wa_outbound_30d']) }}</li></ul></div></div>
<div class="card section-card" style="margin:20px 0"><h2>Retensi per kohort bulan daftar</h2><div class="table-wrap"><table><thead><tr><th>KOHORT</th><th>TOKO</th><th>BULAN 0</th><th>BULAN 1</th><th>BULAN 2</th><th>BULAN 3</th></tr></thead><tbody>
@foreach($data['cohorts'] as $c)<tr><td>{{ $c['month'] }}</td><td>{{ $c['size'] }}</td>@foreach($c['retention'] as $r)<td>{{ $r === null ? '-' : $r.'%' }}</td>@endforeach</tr>@endforeach</tbody></table></div></div>
<div class="card section-card" style="margin-bottom:20px"><h2>Modul yang dipakai (30 hari)</h2><div class="table-wrap"><table><thead><tr><th>MODUL</th><th>TOKO PEMAKAI</th><th>BARIS BARU</th></tr></thead><tbody>
@foreach($data['usage'] as $label => $u)<tr><td>{{ $label }}</td><td>{{ $u['tenants'] }}</td><td>{{ number_format($u['rows']) }}</td></tr>@endforeach</tbody></table></div></div>
<div class="platform-two">
<div class="card section-card"><h2>Per jenis usaha</h2>@foreach($data['by_niche'] as $k => $n)<p>{{ \App\Support\SiteBuilder::TEMPLATES[$k]['label'] ?? $k }}: {{ $n }}</p>@endforeach</div>
<div class="card section-card"><h2>Per paket</h2>@foreach($data['by_plan'] as $k => $n)<p>{{ $plans[$k] ?? $k }}: {{ $n }}</p>@endforeach
    <h2>Sumber transaksi 30 hari</h2>@forelse($data['sales_by_source'] as $k => $n)<p>{{ $k ?: 'tanpa label' }}: {{ number_format($n) }}</p>@empty<p>Belum ada.</p>@endforelse</div></div>
@endsection
