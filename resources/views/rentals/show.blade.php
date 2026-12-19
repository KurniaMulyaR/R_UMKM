@extends('layouts.app')
@section('title', $rental->rental_number)
@section('crumb','Sewa alat')
@section('content')
@php
    $rp = fn ($n) => 'Rp '.number_format((float) $n, 0, ',', '.');
    $fmt = fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('d/m/Y H:i');
    $lateWords = $lateMinutes > 0 ? (intdiv($lateMinutes, 1440) > 0 ? intdiv($lateMinutes, 1440).' hari ' : '').(intdiv($lateMinutes % 1440, 60)).' jam' : '';
@endphp
<div class="page-heading"><div><div class="eyebrow">SEWA ALAT</div><h1>{{ $rental->rental_number }}</h1><p>{{ $labels[$rental->status] }} · {{ $rental->renter_name }}@if($rental->renter_phone) · {{ $rental->renter_phone }}@endif</p></div>
<div style="display:flex;gap:8px;flex-wrap:wrap">@if($whatsappReady && in_array($rental->status, ['booked', 'active'], true) && ($rental->renter_phone || $rental->customer_id))<form method="post" action="{{ route('rentals.remind', $rental->id) }}" onsubmit="return confirm('Kirim pengingat lewat WhatsApp resmi? Tiap pesan template dikenai biaya Meta.')">@csrf<button class="btn btn-secondary">Ingatkan via WhatsApp</button></form>@endif@if($rental->status !== 'cancelled')<a class="btn btn-secondary" target="_blank" href="{{ route('rentals.print', $rental->id) }}">Cetak bukti</a>@endif<a class="btn btn-secondary" href="{{ route('rentals.index') }}">← Kembali</a></div></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
@if($priorTotal > 0 && ($priorLate > 0 || $priorDamaged > 0))
<div class="alert" style="margin-bottom:12px">Catatan peminjam: dari {{ $priorTotal }} sewa selesai sebelumnya, {{ $priorLate }} kali terlambat dan {{ $priorDamaged }} kali ada biaya kerusakan atau kekurangan.</div>
@endif
@if($lateMinutes > 0)<div class="alert" style="margin-bottom:12px"><b>Terlambat {{ $lateWords }}.</b> Perkiraan denda sampai sekarang {{ $rp($projectedLate) }}.</div>@endif
<div class="card section-card" style="padding:16px;margin-bottom:12px">
<div>Ambil: {{ $fmt($rental->starts_at) }} · Kembali: {{ $fmt($rental->due_at) }}@if($rental->returned_at) · Dikembalikan: {{ $fmt($rental->returned_at) }}@endif</div>
<div>Biaya sewa: <b>{{ $rp($rental->rental_fee) }}</b> · Deposit: <b>{{ $rp($rental->deposit_held) }}</b>@if($rental->collateral) · Jaminan: {{ $rental->collateral }}@endif</div>
@if($rental->pickup_condition_note)<div class="muted">Kondisi saat diserahkan: {{ $rental->pickup_condition_note }}</div>@endif
@if($rental->notes)<div class="muted">Catatan: {{ $rental->notes }}</div>@endif
@if($rental->cancel_reason)<div>Alasan batal: {{ $rental->cancel_reason }}</div>@endif
@if($rental->status === 'completed')<div style="margin-top:8px">Denda terlambat {{ $rp($rental->late_fee) }} · Biaya kondisi {{ $rp($rental->condition_charges) }} · Deposit dikembalikan {{ $rp($rental->deposit_refunded) }} · Kekurangan ditagih {{ $rp($rental->extra_collected) }}</div>@endif</div>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>ALAT</th><th>UNIT</th><th>TARIF</th><th>JUMLAH</th><th>BIAYA</th><th>DEPOSIT</th>@if($rental->status === 'completed')<th>KONDISI</th><th>DENDA</th><th>BIAYA KONDISI</th>@endif</tr></thead><tbody>
@foreach($lines as $line)
<tr><td>{{ $line->item_name }}</td><td>{{ $line->unit_code }}</td><td>{{ $rp($line->rate) }}</td><td>{{ $line->periods }}</td><td>{{ $rp($line->line_fee) }}</td><td>{{ $rp($line->deposit_amount) }}</td>
@if($rental->status === 'completed')<td>{{ $conditions[$line->return_condition] ?? '-' }}@if($line->return_note)<div class="muted">{{ $line->return_note }}</div>@endif</td><td>{{ $rp($line->late_charge) }}</td><td>{{ $rp($line->condition_charge) }}</td>@endif</tr>
@endforeach
</tbody></table></div></div>

@if($rental->status === 'booked')
<div class="card form-card" style="margin-top:12px"><h2>Serah terima alat</h2>
<form method="post" action="{{ route('rentals.pickup', $rental->id) }}" class="form-grid" style="grid-template-columns:1fr 2fr auto;align-items:end">@csrf
<label>Bayar sewa + deposit ({{ $rp($rental->rental_fee + $rental->deposit_held) }})<select name="payment_method"><option value="cash">Tunai (butuh shift terbuka)</option><option value="bank_transfer">Transfer / QRIS</option></select></label>
<label>Kondisi alat saat diserahkan<input name="pickup_condition_note" maxlength="2000" value="{{ $rental->pickup_condition_note }}"></label><button class="btn btn-primary">Alat diambil</button></form></div>
<div class="card form-card" style="margin-top:12px"><h2>Batalkan pesanan</h2>
<form method="post" action="{{ route('rentals.cancel', $rental->id) }}" class="form-grid" style="grid-template-columns:2fr auto;align-items:end">@csrf<label>Alasan<input name="reason" required maxlength="255"></label><button class="btn btn-secondary">Batalkan</button></form></div>
@endif

@if($rental->status === 'active')
<div class="card form-card" style="margin-top:12px"><h2>Pengembalian dan penyelesaian deposit</h2>
<form method="post" action="{{ route('rentals.complete', $rental->id) }}">@csrf
<div class="form-grid"><label>Waktu dikembalikan<input type="datetime-local" name="returned_at" value="{{ $now }}"></label></div>
@foreach($lines as $line)
<div class="form-grid" style="grid-template-columns:1.5fr 1.5fr 1fr 1fr 1.5fr;align-items:end;margin-top:8px">
<div><b>{{ $line->item_name }}</b><div class="muted">{{ $line->unit_code }}</div></div>
<label>Kondisi<select name="lines[{{ $line->id }}][condition]">@foreach($conditions as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
<label>Biaya perbaikan<input type="number" min="0" step="any" name="lines[{{ $line->id }}][repair_cost]" placeholder="rusak ringan"></label>
<label>% ganti rugi<input type="number" min="1" max="100" step="any" name="lines[{{ $line->id }}][damage_percent]" value="50" title="rusak berat"></label>
<label>Catatan<input name="lines[{{ $line->id }}][note]" maxlength="255"></label></div>
@endforeach
<div class="form-grid" style="margin-top:12px">
<label>Cara selesaikan sisa deposit / kekurangan<select name="settle_method"><option value="">Tidak ada sisa</option><option value="cash">Tunai (butuh shift terbuka)</option><option value="bank_transfer">Transfer</option><option value="credit">Piutang pelanggan (untuk kekurangan)</option></select></label>
@if($customers->isNotEmpty())<label>Pelanggan untuk piutang<select name="customer_id"><option value="">-</option>@foreach($customers as $customer)<option value="{{ $customer->id }}">{{ $customer->name }}</option>@endforeach</select></label>@endif
</div>
<p class="muted">Denda terlambat dihitung otomatis dari aturan tiap alat. Deposit dipotong untuk denda dan biaya kondisi; sisanya dikembalikan, kekurangannya ditagih.</p>
<div class="form-actions"><button class="btn btn-primary" onclick="return confirm('Selesaikan pengembalian dan deposit?')">Selesaikan sewa</button></div></form></div>
<div class="card form-card" style="margin-top:12px"><h2>Perpanjang sewa</h2>
<form method="post" action="{{ route('rentals.extend', $rental->id) }}" class="form-grid" style="grid-template-columns:1fr 1fr auto;align-items:end">@csrf
<label>Kembali (baru)<input type="datetime-local" name="due_at" required></label>
<label>Bayar tambahan<select name="payment_method"><option value="cash">Tunai (butuh shift terbuka)</option><option value="bank_transfer">Transfer / QRIS</option></select></label><button class="btn btn-secondary">Perpanjang</button></form></div>
@endif
@endsection
