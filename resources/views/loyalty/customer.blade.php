@extends('layouts.app')
@section('title', $customer->name)
@section('crumb','Riwayat pelanggan')
@section('content')
<div class="page-heading"><div><div class="eyebrow">LOYALITAS & CRM</div><h1>{{ $customer->name }}</h1><p>{{ $customer->phone ?: 'Tanpa nomor HP' }}{{ $customer->email ? ' · '.$customer->email : '' }}</p></div><a class="btn btn-secondary" href="{{ route('loyalty.index') }}">Pengaturan loyalitas</a></div>
<div class="stat-grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin-bottom:20px">
<div class="card" style="padding:16px"><span class="muted">Tier</span><h2>{{ $tier['name'] }}</h2><span class="muted">{{ $nextTier ? 'Belanja Rp '.number_format($nextTier['min_spend'] - $customer->loyalty_spend, 0, ',', '.').' lagi ke '.$nextTier['name'] : 'Tier tertinggi' }}</span></div>
<div class="card" style="padding:16px"><span class="muted">Poin aktif</span><h2>{{ number_format($available, 0, ',', '.') }}</h2><span class="muted">{{ $expiringSoon > 0 ? $expiringSoon.' poin hangus dalam 30 hari' : 'Tidak ada yang segera hangus' }}</span></div>
<div class="card" style="padding:16px"><span class="muted">Total belanja</span><h2>Rp {{ number_format($stats->revenue, 0, ',', '.') }}</h2><span class="muted">{{ $stats->visits }} kunjungan</span></div>
<div class="card" style="padding:16px"><span class="muted">Terakhir belanja</span><h2>{{ $stats->last_visit ? \Illuminate\Support\Carbon::parse($stats->last_visit)->format('d M Y') : '—' }}</h2></div>
</div>
<div class="card form-card" style="margin-bottom:20px"><h2>Sesuaikan poin</h2>
<form method="post" action="{{ route('loyalty.adjust', $customer->id) }}">@csrf<div class="form-grid">
<label>Poin (negatif untuk mengurangi)<input name="points" type="number" step="1" required></label>
<label>Alasan<input name="reason" maxlength="200" required placeholder="Contoh: kompensasi keluhan"></label></div>
@if($errors->any())<p class="field-error">{{ $errors->first() }}</p>@endif
<div class="form-actions"><button class="btn btn-primary">Simpan penyesuaian</button></div></form></div>
<div class="card section-card" style="margin-bottom:20px"><h2 style="padding:16px 16px 0">Barang yang sering dibeli</h2><div class="table-wrap"><table><thead><tr><th>BARANG</th><th>JUMLAH</th></tr></thead><tbody>
@forelse($topItems as $item)<tr><td>{{ $item->name }}</td><td>{{ rtrim(rtrim(number_format($item->quantity, 3, '.', ''), '0'), '.') }}</td></tr>@empty<tr><td colspan="2" class="muted">Belum ada pembelian.</td></tr>@endforelse
</tbody></table></div></div>
<div class="card section-card" style="margin-bottom:20px"><h2 style="padding:16px 16px 0">Riwayat belanja</h2><div class="table-wrap"><table><thead><tr><th>NOMOR</th><th>TANGGAL</th><th>TOTAL</th><th>POIN</th><th>STATUS</th></tr></thead><tbody>
@forelse($sales as $sale)<tr><td><a class="td-main" href="{{ route('sales.show', $sale->id) }}">{{ $sale->sale_number }}</a></td><td>{{ \Illuminate\Support\Carbon::parse($sale->sold_at)->format('d M Y H:i') }}</td><td>Rp {{ number_format($sale->grand_total, 0, ',', '.') }}</td><td>+{{ $sale->loyalty_points_earned }}{{ $sale->loyalty_points_redeemed ? ' / −'.$sale->loyalty_points_redeemed : '' }}</td><td><span class="status {{ $sale->status === 'completed' ? '' : 'voided' }}">{{ $sale->status === 'completed' ? 'Selesai' : 'Batal' }}</span></td></tr>@empty<tr><td colspan="5" class="muted">Belum ada transaksi.</td></tr>@endforelse
</tbody></table></div></div>
<div class="card section-card"><h2 style="padding:16px 16px 0">Mutasi poin</h2><div class="table-wrap"><table><thead><tr><th>TANGGAL</th><th>JENIS</th><th>POIN</th><th>KETERANGAN</th></tr></thead><tbody>
@php($types = ['earn' => 'Dapat poin', 'redeem' => 'Tukar poin', 'expire' => 'Hangus', 'adjust' => 'Penyesuaian', 'reverse_earn' => 'Poin ditarik', 'restore' => 'Poin kembali'])
@forelse($ledger as $row)<tr><td>{{ \Illuminate\Support\Carbon::parse($row->created_at)->format('d M Y H:i') }}</td><td>{{ $types[$row->type] ?? $row->type }}</td><td>{{ $row->points > 0 ? '+' : '' }}{{ $row->points }}</td><td>{{ $row->note }}</td></tr>@empty<tr><td colspan="4" class="muted">Belum ada mutasi.</td></tr>@endforelse
</tbody></table></div></div>
@endsection
