@extends('layouts.app')
@section('title','Laporan kerusakan aset')
@section('crumb','Laporan kerusakan')
@section('content')
<div class="page-heading"><div><div class="eyebrow">ASET USAHA</div><h1>Laporan kerusakan</h1><p>Laporan dari karyawan. Jadikan tugas servis, lalu catat biaya servis dari halaman aset.</p></div>
    <div class="page-actions"><a class="btn btn-secondary" href="{{ route('assets.index') }}">← Aset usaha</a>
        <a class="btn btn-secondary" href="{{ route('assets.damage.index', ['status' => $status === 'active' ? 'closed' : 'active']) }}">{{ $status === 'active' ? 'Lihat yang selesai' : 'Lihat yang aktif' }}</a></div></div>
<div class="card section-card">
@forelse($reports as $report)
    <div style="border-bottom:1px solid var(--border,#e5e7eb);padding:10px 0">
        <b><a href="{{ route('assets.show', $report->business_asset_id) }}">{{ $report->asset_code }} {{ $report->asset_name }}</a></b>
        <span class="status {{ $report->status === 'resolved' ? 'ready' : 'pending' }}">{{ ['open' => 'Baru', 'in_service' => 'Diservis', 'resolved' => 'Selesai'][$report->status] ?? $report->status }}</span>
        <p style="margin:4px 0">{{ $report->description }}</p>
        <small class="muted">Dilaporkan {{ $report->employee_name ?? 'karyawan' }} · {{ \Illuminate\Support\Carbon::parse($report->created_at)->format('d M Y H:i') }}@if($report->resolution_note) · Catatan: {{ $report->resolution_note }}@endif</small>
        @if($report->photo_path)<div><a href="{{ route('assets.damage.photo', $report->id) }}" target="_blank" rel="noopener">Lihat foto</a></div>@endif
        @if($report->status === 'open')<form method="post" action="{{ route('assets.damage.take', $report->id) }}" style="display:inline">@csrf<button class="btn btn-secondary">Jadikan tugas servis</button></form>@endif
        @if($report->status !== 'resolved')<form method="post" action="{{ route('assets.damage.resolve', $report->id) }}" style="display:inline-flex;gap:6px">@csrf<input name="resolution_note" maxlength="500" placeholder="Catatan penyelesaian (opsional)"><button class="btn btn-secondary">Tandai selesai</button></form>@endif
    </div>
@empty<p class="muted">Tidak ada laporan.</p>@endforelse
</div>
@endsection
