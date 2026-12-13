@extends('layouts.app')
@section('title','Loyalitas')
@section('crumb','Loyalitas')
@section('content')
<div class="page-heading"><div><div class="eyebrow">ANGGOTA</div><h1>Loyalitas</h1><p>Atur poin dan tier anggota. Poin yang tersedia bisa digunakan saat transaksi di kasir.</p></div></div>
<div class="card form-card" style="margin-bottom:20px"><h2>Pengaturan poin & tier</h2>
<form method="post" action="{{ route('loyalty.settings') }}">@csrf @method('PUT')
<div class="form-grid">
<label>Program loyalitas<select name="enabled"><option value="1" @selected($settings['enabled'])>Aktif</option><option value="0" @selected(! $settings['enabled'])>Nonaktif</option></select></label>
<label>1 poin per belanja (Rp)<input name="earn_per" type="number" min="1" step="1" value="{{ (int) $settings['earn_per'] }}" required></label>
<label>Nilai 1 poin saat ditukar (Rp)<input name="redeem_value" type="number" min="1" step="1" value="{{ (int) $settings['redeem_value'] }}" required></label>
<label>Minimal tukar (poin)<input name="min_redeem" type="number" min="1" value="{{ $settings['min_redeem'] }}" required></label>
<label>Maksimal tukar (% belanja)<input name="max_redeem_percent" type="number" min="1" max="100" step="0.01" value="{{ rtrim(rtrim(number_format($settings['max_redeem_percent'], 2, '.', ''), '0'), '.') }}" required></label>
<label>Poin hangus setelah (bulan, 0 = tidak hangus)<input name="expiry_months" type="number" min="0" max="120" value="{{ $settings['expiry_months'] }}" required></label>
</div>
<h3 style="margin:16px 0 8px">Tier pelanggan</h3>
<div class="form-grid">
@for($i = 0; $i < 4; $i++)
    @php($tier = $settings['tiers'][$i] ?? ['name' => '', 'min_spend' => '', 'multiplier' => ''])
    <label>Tier {{ $i + 1 }} · nama<input name="tiers[{{ $i }}][name]" maxlength="40" value="{{ $tier['name'] }}"></label>
    <label>Total belanja mulai (Rp)<input name="tiers[{{ $i }}][min_spend]" type="number" min="0" value="{{ $tier['min_spend'] !== '' ? (int) $tier['min_spend'] : '' }}"></label>
    <label>Pengali poin<input name="tiers[{{ $i }}][multiplier]" type="number" min="0" max="10" step="0.05" value="{{ $tier['multiplier'] }}"></label>
@endfor
</div>
<p class="muted" style="margin-top:8px">Tier pertama harus mulai dari Rp 0. Pengali 1,5 berarti poin yang didapat 1,5 kali lipat. Poin beredar saat ini: {{ number_format($outstandingPoints, 0, ',', '.') }}.</p>
@error('tiers')<p class="field-error">{{ $message }}</p>@enderror
<div class="form-actions"><button class="btn btn-primary">Simpan pengaturan</button></div></form></div>

<div class="card section-card"><h2 style="padding:16px 16px 0">Pelanggan teratas</h2><div class="table-wrap"><table>
<thead><tr><th>PELANGGAN</th><th>TOTAL BELANJA</th><th>POIN</th></tr></thead><tbody>
@forelse($topCustomers as $customer)
<tr><td><a class="td-main" href="{{ route('loyalty.customer', $customer->id) }}">{{ $customer->name }}</a></td><td>Rp {{ number_format($customer->loyalty_spend, 0, ',', '.') }}</td><td>{{ number_format($customer->loyalty_points, 0, ',', '.') }}</td></tr>
@empty
<tr><td colspan="3"><div class="empty-state"><b>Belum ada data</b><span>Pelanggan muncul setelah belanja dengan program aktif.</span></div></td></tr>
@endforelse
</tbody></table></div></div>
@endsection
