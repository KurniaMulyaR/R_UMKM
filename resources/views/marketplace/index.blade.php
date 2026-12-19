@extends('layouts.app')
@section('title','Marketplace')
@section('crumb','Marketplace')
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.'); @endphp
<div class="page-heading"><div><div class="eyebrow">KANAL ONLINE</div><h1>Marketplace</h1><p>Satu stok dan satu pembukuan untuk kasir, Shopee, Tokopedia, dan TikTok Shop. Mode saat ini: ekspor stok/harga dan impor pesanan lewat file CSV. Sambungan API otomatis menunggu persetujuan platform.</p></div></div>
@if(session('success'))<div class="alert success">{{ session('success') }}</div>@endif
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<div class="card form-card"><h2>Tambah kanal</h2>
<form method="post" action="{{ route('marketplace.store') }}" class="form-grid" style="grid-template-columns:repeat(3,1fr);align-items:end">@csrf
<label>Marketplace<select name="key">@foreach($labels as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
<label>Nama tampilan<input name="name" maxlength="80" placeholder="Opsional"></label>
<label>Buffer stok (unit)<input type="number" name="stock_buffer" min="0" step="1" value="0"></label>
<label>Markup harga (%)<input type="number" name="price_markup_percent" min="0" step="0.01" value="0"></label>
<label>Komisi (%)<input type="number" name="commission_percent" min="0" step="0.01" value="0"></label>
<label>Biaya layanan (%)<input type="number" name="service_fee_percent" min="0" step="0.01" value="0"></label>
<div class="form-actions"><button class="btn btn-primary">Tambah kanal</button></div></form>
<p class="muted">Stok sumber memakai outlet yang sedang aktif. Komisi dan biaya layanan hanya perkiraan; angka sebenarnya diisi saat dana cair.</p></div>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>KANAL</th><th>STATUS</th><th>BUFFER</th><th>MARKUP</th><th>BIAYA</th><th></th></tr></thead><tbody>
@forelse($channels as $channel)<tr><td>{{ $channel->name }}</td><td>{{ $channel->is_active ? 'Aktif' : 'Nonaktif' }}</td><td>{{ rtrim(rtrim(number_format($channel->stock_buffer, 2, ',', '.'), '0'), ',') }}</td><td>{{ $channel->price_markup_percent + 0 }}%</td><td>{{ $channel->commission_percent + $channel->service_fee_percent }}%</td><td><a class="btn btn-secondary" href="{{ route('marketplace.show', $channel->id) }}">Kelola</a></td></tr>
@empty<tr><td colspan="6" class="muted">Belum ada kanal.</td></tr>@endforelse</tbody></table></div></div>
<form method="get" class="card form-card" style="margin-top:12px;display:flex;gap:10px;align-items:end"><label>Dari<input type="date" name="from" value="{{ $from }}"></label><label>Sampai<input type="date" name="to" value="{{ $to }}"></label><button class="btn btn-secondary">Tampilkan</button></form>
<div class="card section-card"><h2 style="padding:14px 14px 0">Laporan per kanal</h2><div class="table-wrap"><table><thead><tr><th>KANAL</th><th class="text-right">PESANAN</th><th class="text-right">PENJUALAN BERSIH</th><th class="text-right">HPP</th><th class="text-right">BIAYA PLATFORM</th><th class="text-right">MARGIN BERSIH</th></tr></thead><tbody>
@forelse($report as $row)<tr><td>{{ $row['name'] }}</td><td class="text-right">{{ $row['orders'] }}</td><td class="text-right">{{ $rp($row['net']) }}</td><td class="text-right">{{ $rp($row['cogs']) }}</td><td class="text-right">{{ $rp($row['fees']) }}</td><td class="text-right"><b>{{ $rp($row['margin']) }}</b></td></tr>
@empty<tr><td colspan="6" class="muted">Belum ada penjualan pada periode ini.</td></tr>@endforelse</tbody></table></div></div>
@endsection
