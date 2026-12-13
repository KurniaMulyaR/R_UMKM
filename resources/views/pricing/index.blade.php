@extends('layouts.app')
@section('title','Harga & loyalitas')
@section('crumb','Harga & loyalitas')
@section('content')
<div class="page-heading"><div><div class="eyebrow">ANGGOTA &amp; HARGA</div><h1>Harga &amp; loyalitas</h1><p>Kelola promo, voucher, poin anggota, dan persetujuan diskon dari satu tempat.</p></div></div>

<nav aria-label="Pengaturan harga dan diskon" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:18px">
    <a class="btn {{ $tab === 'promos' ? 'btn-primary' : 'btn-secondary' }}" href="{{ route('pricing.index', ['tab' => 'promos']) }}" @if($tab === 'promos') aria-current="page" @endif>Promo &amp; harga</a>
    <a class="btn {{ $tab === 'vouchers' ? 'btn-primary' : 'btn-secondary' }}" href="{{ route('pricing.index', ['tab' => 'vouchers']) }}" @if($tab === 'vouchers') aria-current="page" @endif>Voucher</a>
    <a class="btn {{ $tab === 'loyalty' ? 'btn-primary' : 'btn-secondary' }}" href="{{ route('pricing.index', ['tab' => 'loyalty']) }}" @if($tab === 'loyalty') aria-current="page" @endif>Poin &amp; tier</a>
    <a class="btn {{ $tab === 'pin' ? 'btn-primary' : 'btn-secondary' }}" href="{{ route('pricing.index', ['tab' => 'pin']) }}" @if($tab === 'pin') aria-current="page" @endif>Persetujuan diskon</a>
</nav>

@if($tab === 'promos')
    <div class="card form-card" style="margin-bottom:20px">
        <div class="section-title"><h2>{{ $promo ? 'Ubah promo' : 'Buat promo' }}</h2>@if($promo)<a class="small-link" href="{{ route('pricing.index', ['tab' => 'promos']) }}">Batal mengubah</a>@endif</div>
        @include('promos._form')
        @if($errors->any())<p class="field-error">{{ $errors->first() }}</p>@endif
    </div>
    <div class="card section-card"><div class="table-wrap"><table>
        <thead><tr><th>PROMO</th><th>ATURAN</th><th>PERIODE</th><th>STATUS</th><th>AKSI</th></tr></thead><tbody>
        @forelse($promos as $item)
            <tr>
                <td><a class="td-main" href="{{ route('pricing.index', ['tab' => 'promos', 'promo' => $item->id]) }}">{{ $item->name }}</a><span class="td-sub">{{ $types[$item->type] }}{{ $item->is_stackable ? ' · boleh digabung' : '' }}</span></td>
                <td>{{ $item->summary }}</td>
                <td>{{ $item->starts_on || $item->ends_on ? ($item->starts_on ? \Illuminate\Support\Carbon::parse($item->starts_on)->format('d M Y') : 'Sekarang').' – '.($item->ends_on ? \Illuminate\Support\Carbon::parse($item->ends_on)->format('d M Y') : 'Tanpa batas') : 'Tanpa batas' }}</td>
                <td><span class="status {{ $item->state === 'Berlaku' ? '' : 'voided' }}">{{ $item->state }}</span></td>
                <td style="display:flex;gap:6px;align-items:center"><a class="btn btn-secondary" href="{{ route('pricing.index', ['tab' => 'promos', 'promo' => $item->id]) }}">Edit</a><form method="post" action="{{ route('promos.toggle', $item->id) }}">@csrf<button class="btn btn-secondary">{{ $item->is_active ? 'Nonaktifkan' : 'Aktifkan' }}</button></form></td>
            </tr>
        @empty
            <tr><td colspan="5"><div class="empty-state"><div class="empty-icon">%</div><b>Belum ada promo</b><span>Buat promo pertama di atas.</span></div></td></tr>
        @endforelse
        </tbody></table></div></div>
@elseif($tab === 'vouchers')
    <div class="card form-card" style="margin-bottom:20px"><h2>Buat voucher</h2>
        <form method="post" action="{{ route('loyalty.vouchers.store') }}">@csrf
            <div class="form-grid">
                <label>Kode<input name="code" maxlength="40" required placeholder="HEMAT10" value="{{ old('code') }}"></label>
                <label>Nama voucher<input name="name" maxlength="160" required value="{{ old('name') }}"></label>
                <label>Jenis<select name="discount_kind"><option value="fixed">Nominal (Rp)</option><option value="percent">Persen (%)</option></select></label>
                <label>Nilai<input name="discount_value" type="number" min="1" step="0.01" required value="{{ old('discount_value') }}"></label>
                <label>Minimal belanja (Rp)<input name="min_purchase" type="number" min="0" value="{{ old('min_purchase', 0) }}"></label>
                <label>Batas diskon persen (Rp)<input name="max_discount" type="number" min="1" value="{{ old('max_discount') }}"></label>
                <label>Kuota pemakaian<input name="usage_limit" type="number" min="1" placeholder="Tanpa batas" value="{{ old('usage_limit') }}"></label>
                <label>Mulai<input name="starts_on" type="date" value="{{ old('starts_on') }}"></label>
                <label>Berakhir<input name="ends_on" type="date" value="{{ old('ends_on') }}"></label>
                <label class="check-row"><input type="checkbox" name="once_per_customer" value="1"> Satu kali per pelanggan</label>
            </div>
            @if($errors->any())<p class="field-error">{{ $errors->first() }}</p>@endif
            <div class="form-actions"><button class="btn btn-primary">Simpan voucher</button></div>
        </form>
    </div>
    <div class="card section-card"><div class="table-wrap"><table>
        <thead><tr><th>VOUCHER</th><th>DISKON</th><th>SYARAT</th><th>PEMAKAIAN</th><th>STATUS</th><th>AKSI</th></tr></thead><tbody>
        @forelse($vouchers as $voucher)
            <tr>
                <td><b class="td-main">{{ $voucher->code }}</b><span class="td-sub">{{ $voucher->name }}</span></td>
                <td>{{ $voucher->discount_kind === 'percent' ? rtrim(rtrim(number_format($voucher->discount_value, 2, '.', ''), '0'), '.').'%' .($voucher->max_discount ? ' (maks Rp '.number_format($voucher->max_discount, 0, ',', '.').')' : '') : 'Rp '.number_format($voucher->discount_value, 0, ',', '.') }}</td>
                <td>{{ $voucher->min_purchase > 0 ? 'Min Rp '.number_format($voucher->min_purchase, 0, ',', '.') : 'Tanpa minimal' }}{{ $voucher->once_per_customer ? ' · 1x per pelanggan' : '' }}<span class="td-sub">{{ $voucher->starts_on || $voucher->ends_on ? ($voucher->starts_on ?: 'Sekarang').' – '.($voucher->ends_on ?: 'Tanpa batas') : 'Tanpa batas waktu' }}</span></td>
                <td>{{ $voucher->used_count }}{{ $voucher->usage_limit ? ' / '.$voucher->usage_limit : '' }}</td>
                <td><span class="status {{ $voucher->state === 'Berlaku' ? '' : 'voided' }}">{{ $voucher->state }}</span></td>
                <td><form method="post" action="{{ route('loyalty.vouchers.toggle', $voucher->id) }}">@csrf<button class="btn btn-secondary">{{ $voucher->is_active ? 'Nonaktifkan' : 'Aktifkan' }}</button></form></td>
            </tr>
        @empty
            <tr><td colspan="6"><div class="empty-state"><div class="empty-icon">%</div><b>Belum ada voucher</b><span>Buat voucher pertama di atas.</span></div></td></tr>
        @endforelse
        </tbody></table></div></div>
@elseif($tab === 'loyalty')
    <div class="card form-card" style="margin-bottom:20px"><h2>Pengaturan poin &amp; tier</h2>
        <form method="post" action="{{ route('loyalty.settings') }}">@csrf @method('PUT')
            <div class="form-grid">
                <label>Program loyalitas<select name="enabled"><option value="1" @selected($loyaltySettings['enabled'])>Aktif</option><option value="0" @selected(! $loyaltySettings['enabled'])>Nonaktif</option></select></label>
                <label>1 poin per belanja (Rp)<input name="earn_per" type="number" min="1" step="1" value="{{ (int) $loyaltySettings['earn_per'] }}" required></label>
                <label>Nilai 1 poin saat ditukar (Rp)<input name="redeem_value" type="number" min="1" step="1" value="{{ (int) $loyaltySettings['redeem_value'] }}" required></label>
                <label>Minimal tukar (poin)<input name="min_redeem" type="number" min="1" value="{{ $loyaltySettings['min_redeem'] }}" required></label>
                <label>Maksimal tukar (% belanja)<input name="max_redeem_percent" type="number" min="1" max="100" step="0.01" value="{{ rtrim(rtrim(number_format($loyaltySettings['max_redeem_percent'], 2, '.', ''), '0'), '.') }}" required></label>
                <label>Poin hangus setelah (bulan, 0 = tidak hangus)<input name="expiry_months" type="number" min="0" max="120" value="{{ $loyaltySettings['expiry_months'] }}" required></label>
            </div>
            <h3 style="margin:16px 0 8px">Tier pelanggan</h3>
            <div class="form-grid">
                @for($i = 0; $i < 4; $i++)
                    @php($tier = $loyaltySettings['tiers'][$i] ?? ['name' => '', 'min_spend' => '', 'multiplier' => ''])
                    <label>Tier {{ $i + 1 }} · nama<input name="tiers[{{ $i }}][name]" maxlength="40" value="{{ $tier['name'] }}"></label>
                    <label>Total belanja mulai (Rp)<input name="tiers[{{ $i }}][min_spend]" type="number" min="0" value="{{ $tier['min_spend'] !== '' ? (int) $tier['min_spend'] : '' }}"></label>
                    <label>Pengali poin<input name="tiers[{{ $i }}][multiplier]" type="number" min="0" max="10" step="0.05" value="{{ $tier['multiplier'] }}"></label>
                @endfor
            </div>
            <p class="muted" style="margin-top:8px">Tier pertama mulai dari Rp 0. Pengali 1,5 berarti pelanggan mendapat 1,5 kali poin. Total poin beredar: {{ number_format($outstandingPoints, 0, ',', '.') }}.</p>
            @error('tiers')<p class="field-error">{{ $message }}</p>@enderror
            @if($errors->any() && ! $errors->has('tiers'))<p class="field-error">{{ $errors->first() }}</p>@endif
            <div class="form-actions"><button class="btn btn-primary">Simpan pengaturan</button></div>
        </form>
    </div>
    <div class="card section-card"><h2 style="padding:16px 16px 0">Pelanggan teratas</h2><div class="table-wrap"><table>
        <thead><tr><th>PELANGGAN</th><th>TOTAL BELANJA</th><th>POIN</th></tr></thead><tbody>
        @forelse($topCustomers as $customer)
            <tr><td><a class="td-main" href="{{ route('loyalty.customer', $customer->id) }}">{{ $customer->name }}</a></td><td>Rp {{ number_format($customer->loyalty_spend, 0, ',', '.') }}</td><td>{{ number_format($customer->loyalty_points, 0, ',', '.') }}</td></tr>
        @empty
            <tr><td colspan="3"><div class="empty-state"><b>Belum ada data</b><span>Pelanggan muncul setelah berbelanja dengan program poin aktif.</span></div></td></tr>
        @endforelse
        </tbody></table></div></div>
@else
    <div class="page-heading" style="margin-top:4px"><div><h2>Persetujuan diskon kasir</h2><p>Diskon manual di atas batas meminta PIN owner atau manager dan tercatat di audit log.</p></div></div>
    @if(($currentRole->key ?? '') === 'owner')
        <div class="card form-card" style="margin-bottom:20px"><h2>Aturan persetujuan</h2>
            <form method="post" action="{{ route('approval-pin.settings') }}">@csrf @method('PUT')
                <div class="form-grid">
                    <label>Persetujuan PIN<select name="enabled"><option value="1" @selected($settings['enabled'])>Aktif</option><option value="0" @selected(! $settings['enabled'])>Nonaktif</option></select></label>
                    <label>Batas tanpa PIN (% dari belanja)<input name="limit_percent" type="number" min="0" max="100" step="0.01" value="{{ rtrim(rtrim(number_format($settings['limit_percent'], 2, '.', ''), '0'), '.') ?: 0 }}" required></label>
                </div>
                <p class="muted">Isi 0 agar semua potongan manual dari kasir perlu PIN. Owner dan manager tidak perlu PIN.</p>
                <div class="form-actions"><button class="btn btn-primary">Simpan aturan</button></div>
            </form>
        </div>
    @endif
    <div class="card form-card"><h2>{{ $hasPin ? 'Ganti PIN saya' : 'Buat PIN saya' }}</h2>
        <form method="post" action="{{ route('approval-pin.update') }}">@csrf @method('PUT')
            <div class="form-grid">
                <label>PIN baru (4–8 angka)<input name="pin" type="password" inputmode="numeric" pattern="[0-9]{4,8}" maxlength="8" required autocomplete="new-password"></label>
                <label>Ulangi PIN<input name="pin_confirmation" type="password" inputmode="numeric" pattern="[0-9]{4,8}" maxlength="8" required autocomplete="new-password"></label>
                <label>Kata sandi akun<input name="password" type="password" required autocomplete="current-password"></label>
            </div>
            @if($errors->any())<p class="field-error">{{ $errors->first() }}</p>@endif
            <div class="form-actions"><button class="btn btn-primary">Simpan PIN</button></div>
        </form>
    </div>
@endif
@endsection
