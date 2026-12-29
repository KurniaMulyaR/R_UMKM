@extends('layouts.app')
@section('title','Laporan aset')
@section('crumb','Laporan aset')
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.'); $statusLabel = ['active' => 'Dipakai', 'inactive' => 'Tidak dipakai', 'disposed' => 'Dilepas']; @endphp
<div class="page-heading"><div><div class="eyebrow">LAPORAN</div><h1>Laporan aset</h1><p>Nilai buku, umur, biaya perawatan, dan penyusutan komersial dibanding fiskal.</p></div>
    <div class="page-actions"><a class="btn btn-secondary" href="{{ route('assets.index') }}">← Aset usaha</a> <a class="btn btn-secondary" href="{{ route('assets.report', ['year' => $year, 'format' => 'csv']) }}">Unduh CSV (Excel)</a>
        <form method="get" style="display:inline-flex;gap:6px"><input type="number" name="year" value="{{ $year }}" min="2000" max="{{ now()->year + 1 }}" style="width:90px" aria-label="Tahun"><button class="btn btn-secondary">Tampilkan</button></form></div></div>
<div class="feature-summary" style="grid-template-columns:repeat(4,minmax(0,1fr))">
    <div class="card feature-stat"><div><small>Harga perolehan (aset berjalan)</small><b>{{ $rp($totals['cost']) }}</b></div></div>
    <div class="card feature-stat"><div><small>Nilai buku</small><b>{{ $rp($totals['bookValue']) }}</b></div></div>
    <div class="card feature-stat"><div><small>Penyusutan komersial {{ $year }}</small><b>{{ $rp($totals['commercial']) }}</b></div></div>
    <div class="card feature-stat"><div><small>Penyusutan fiskal {{ $year }}</small><b>{{ $rp($totals['fiscal']) }}</b></div></div>
</div>
@if($totals['unclassified'] > 0)<p class="muted">{{ $totals['unclassified'] }} aset belum punya kelompok fiskal, jadi belum masuk hitungan fiskal. Penyusutan fiskal hanya perkiraan untuk laporan pajak; konfirmasikan ke akuntan.</p>@endif

<div class="card section-card"><h2>Daftar aset dan nilai buku</h2>
    <div class="table-wrap"><table class="table"><thead><tr><th>Aset</th><th>Status</th><th>Umur</th><th class="num">Perolehan</th><th class="num">Nilai buku</th><th class="num">Komersial {{ $year }}</th><th class="num">Fiskal {{ $year }}</th></tr></thead><tbody>
    @forelse($assets as $asset)<tr>
        <td class="td-main"><a href="{{ route('assets.show', $asset->id) }}">{{ $asset->name }}</a><span class="td-sub">{{ $asset->code }} · {{ $categories[$asset->category] ?? $asset->category }}{{ $asset->responsible_name ? ' · PJ '.$asset->responsible_name : '' }}</span></td>
        <td>{{ $asset->rental && $asset->rental['current'] ? 'Disewakan' : ($statusLabel[$asset->status] ?? $asset->status) }}</td><td>{{ $asset->age_label }}</td>
        <td class="num">{{ $rp($asset->purchase_cost) }}</td><td class="num">{{ $rp($asset->book_value) }}</td>
        <td class="num">{{ $rp($asset->year_commercial) }}</td><td class="num">{{ $asset->year_fiscal === null ? '—' : $rp($asset->year_fiscal) }}</td>
    </tr>@empty<tr><td colspan="7" class="muted">Belum ada aset.</td></tr>@endforelse
    </tbody></table></div></div>

<div class="card section-card"><h2>Hampir habis umur manfaat</h2>
    @forelse($nearEnd as $asset)<p><a href="{{ route('assets.show', $asset->id) }}">{{ $asset->name }}</a> — umur terpakai {{ $asset->life_used_percent }}%, nilai buku {{ $rp($asset->book_value) }}</p>@empty<p class="muted">Tidak ada aset yang umur manfaatnya hampir habis.</p>@endforelse</div>

<div class="card section-card"><h2>Alat sewa: pendapatan vs biaya servis</h2>
    @php $rented = $assets->filter(fn ($asset) => $asset->rental); @endphp
    @forelse($rented as $asset)<p><a href="{{ route('assets.show', $asset->id) }}">{{ $asset->name }}</a> — pendapatan sewa {{ $rp($asset->rental['revenue']) }}, biaya perawatan {{ $rp($asset->maintenance_total) }}, selisih {{ $rp($asset->rental['revenue'] - $asset->maintenance_total) }}</p>@empty<p class="muted">Belum ada aset yang ditautkan ke unit sewa.</p>@endforelse</div>

<div class="card section-card"><h2>Aset menganggur</h2>
    @forelse($idle as $asset)<p><a href="{{ route('assets.show', $asset->id) }}">{{ $asset->name }}</a> — tidak dipakai, nilai buku {{ $rp($asset->book_value) }}</p>@empty<p class="muted">Tidak ada aset yang ditandai tidak dipakai.</p>@endforelse</div>

<div class="card section-card"><h2>Biaya perawatan per aset ({{ $year }})</h2>
    @forelse($maintenanceRanking as $asset)<p><a href="{{ route('assets.show', $asset->id) }}">{{ $asset->name }}</a> — {{ $rp($asset->year_maintenance) }}</p>@empty<p class="muted">Tidak ada biaya perawatan di {{ $year }}.</p>@endforelse</div>

<div class="card section-card"><h2>Penyusutan yang sudah diposting per bulan ({{ $year }})</h2>
    @forelse($monthly as $period => $total)<p>{{ $period }} — {{ $rp($total) }}</p>@empty<p class="muted">Belum ada penyusutan diposting di {{ $year }}.</p>@endforelse</div>
@endsection
