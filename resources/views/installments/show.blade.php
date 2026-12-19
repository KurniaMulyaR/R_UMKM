@extends('layouts.app')
@section('title', $contract->contract_number)
@section('crumb','Cicilan syariah')
@section('content')
@php
    $rp = fn ($n) => 'Rp '.number_format((float) $n, 0, ',', '.');
    $d = fn ($v) => \Illuminate\Support\Carbon::parse($v)->format('d/m/Y');
    $nextPending = $schedules->firstWhere('status', 'pending');
    $methodSelect = fn () => collect($methods)->map(fn ($label, $key) => '<option value="'.$key.'">'.$label.'</option>')->implode('');
@endphp
<div class="page-heading"><div><div class="eyebrow">CICILAN SYARIAH</div><h1>{{ $contract->contract_number }}</h1><p>{{ $labels[$contract->status] }} · {{ $customer->name }}@if($contract->restructure_count > 0) · dijadwalkan ulang {{ $contract->restructure_count }}x @endif</p></div>
<div style="display:flex;gap:8px;flex-wrap:wrap">@if($contract->status !== 'rejected')<a class="btn btn-secondary" target="_blank" href="{{ route('installments.contract', $contract->id) }}">Cetak akad</a>@endif<a class="btn btn-secondary" href="{{ route('installments.index') }}">← Kembali</a></div></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<div class="card section-card" style="padding:16px;margin-bottom:12px">
<div>Harga tunai: <b>{{ $rp($contract->cash_price) }}</b> · Uang muka: {{ $rp($contract->down_payment) }} · Pokok pembiayaan: {{ $rp($contract->financed_amount) }}</div>
<div>Margin: <b>{{ $rp($contract->margin_total) }}</b> ({{ rtrim(rtrim(number_format($contract->margin_rate_year, 3, ',', '.'), '0'), ',') }}% / tahun, tetap) · Total bayar: <b>{{ $rp($contract->total_payable) }}</b> · Tenor {{ $contract->tenor_months }} bulan</div>
@if($contract->occupation || $contract->income_note || $contract->guarantor)<div class="muted">Pekerjaan: {{ $contract->occupation ?: '-' }} · Penghasilan: {{ $contract->income_note ?: '-' }} · Penjamin: {{ $contract->guarantor ?: '-' }}</div>@endif
@if($contract->reject_reason)<div>Alasan ditutup: {{ $contract->reject_reason }}</div>@endif
@if($sale)<div>Penjualan kasir: <a href="{{ route('sales.show', $sale->id) }}">{{ $sale->sale_number }}</a></div>@endif</div>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>BARANG</th><th>JUMLAH</th><th>HARGA TUNAI</th><th>TOTAL</th></tr></thead><tbody>
@foreach($items as $item)<tr><td>{{ $item->name_snapshot }}</td><td>{{ rtrim(rtrim(number_format((float) $item->quantity, 4, ',', '.'), '0'), ',') }}</td><td>{{ $rp($item->unit_price) }}</td><td>{{ $rp($item->line_total) }}</td></tr>@endforeach
</tbody></table></div></div>

@if($contract->status === 'pending')
<div class="card form-card" style="margin-top:12px"><h2>Persetujuan</h2><form method="post" action="{{ route('installments.approve', $contract->id) }}">@csrf<button class="btn btn-primary">Setujui pengajuan</button></form></div>
@endif
@if($contract->status === 'approved')
<div class="card form-card" style="margin-top:12px"><h2>Serah barang</h2><p class="muted">Membuat penjualan kredit di kasir (stok keluar), mengunci margin, dan mencatat uang muka {{ $rp($contract->down_payment) }}. Butuh shift kasir terbuka.</p>
<form method="post" action="{{ route('installments.activate', $contract->id) }}" class="form-grid" style="grid-template-columns:1fr auto;align-items:end" onsubmit="return confirm('Serahkan barang dan aktifkan akad?')">@csrf<label>Uang muka dibayar via<select name="method">{!! $methodSelect() !!}</select></label><button class="btn btn-primary">Serahkan barang</button></form></div>
@endif
@if(in_array($contract->status, ['pending', 'approved'], true))
<div class="card form-card" style="margin-top:12px"><h2>Tolak / batalkan</h2><form method="post" action="{{ route('installments.reject', $contract->id) }}" class="form-grid" style="grid-template-columns:2fr auto;align-items:end">@csrf<label>Alasan<input name="reason" required maxlength="255"></label><button class="btn btn-secondary">Tutup pengajuan</button></form></div>
@endif

@if($schedules->isNotEmpty() && $contract->status !== 'rejected')
<h2 style="margin-top:20px">Jadwal cicilan</h2>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>#</th><th>JATUH TEMPO</th><th>POKOK</th><th>MARGIN</th><th>CICILAN</th><th>STATUS</th><th></th></tr></thead><tbody>
@foreach($schedules as $row)
@php $isLate = $row->status === 'pending' && $row->due_date < $today; @endphp
<tr><td>{{ $row->sequence }}</td><td>{{ $d($row->due_date) }}</td><td>{{ $rp($row->principal_amount) }}</td><td>{{ $rp($row->margin_amount) }}</td><td>{{ $rp($row->amount) }}</td>
<td>@if($row->status === 'paid')Lunas {{ $d($row->paid_at) }}@elseif($row->paid_amount > 0)Dibayar sebagian {{ $rp($row->paid_amount) }}, sisa {{ $rp($row->amount - $row->paid_amount) }} @if($isLate)<b style="color:#b42318">· terlambat</b>@endif @elseif($isLate)<b style="color:#b42318">Terlambat</b>@if($row->late_reason) · {{ $row->late_reason === 'able' ? 'mampu, menunda' : 'tidak mampu' }}@endif @else Belum jatuh tempo @endif</td>
<td>@if($row->status === 'pending' && $contract->status === 'active')@if($whatsappReady)<form method="post" action="{{ route('installments.remind-whatsapp', [$contract->id, $row->id]) }}" style="display:inline" onsubmit="return confirm('Kirim pengingat lewat WhatsApp resmi? Tiap pesan template dikenai biaya Meta.')">@csrf<button class="btn btn-secondary">Kirim WA resmi</button></form> @endif<form method="post" action="{{ route('installments.remind', [$contract->id, $row->id]) }}" target="_blank" style="display:inline">@csrf<button class="btn btn-secondary">{{ $whatsappReady ? 'Buka chat WA' : 'Ingatkan via WA' }}</button></form>@endif
@if($isLate && $contract->status === 'active')<form method="post" action="{{ route('installments.late', [$contract->id, $row->id]) }}" style="display:flex;gap:6px">@csrf<select name="late_reason"><option value="able" @selected($row->late_reason === 'able')>Mampu, menunda</option><option value="unable" @selected($row->late_reason === 'unable')>Tidak mampu</option></select><input name="late_note" placeholder="catatan komunikasi" maxlength="255" value="{{ $row->late_note }}"><button class="btn btn-secondary">Tandai</button></form>@endif</td></tr>
@endforeach
</tbody></table></div></div>
@endif

@if($contract->status === 'active' && $nextPending)
<div class="card form-card" style="margin-top:12px"><h2>Terima cicilan ke-{{ $nextPending->sequence }} (sisa {{ $rp($nextPending->amount - $nextPending->paid_amount) }})</h2>
<form method="post" action="{{ route('installments.pay', $contract->id) }}" class="form-grid" style="grid-template-columns:1fr 1fr 1fr auto;align-items:end">@csrf
<label>Metode<select name="method">{!! $methodSelect() !!}</select></label>
<label>Nominal <span class="optional">kosong = lunas cicilan ini</span><input type="number" name="amount" min="1" step="any" max="{{ $nextPending->amount - $nextPending->paid_amount }}"></label>
<label><span><input type="checkbox" name="charge_fine" value="1" @disabled(! $settings['fine_enabled'])> Kenakan denda {{ $rp($settings['fine_amount']) }} @unless($settings['fine_enabled'])<span class="muted">(belum diaktifkan)</span>@endunless</span></label>
<button class="btn btn-primary">Terima pembayaran</button></form>
<p class="muted">Tidak ada margin tambahan karena terlambat. Denda hanya untuk cicilan lewat jatuh tempo yang ditandai "mampu tetapi menunda".</p></div>
<div class="card form-card" style="margin-top:12px"><h2>Pelunasan dipercepat</h2><p class="muted">Sisa pokok {{ $rp($remainingPrincipal) }} + sisa margin {{ $rp($remainingMargin) }} − potongan margin {{ $rp($earlyDiscount) }} = <b>{{ $rp($remainingPrincipal + $remainingMargin - $earlyDiscount) }}</b></p>
<form method="post" action="{{ route('installments.settle', $contract->id) }}" class="form-grid" style="grid-template-columns:1fr auto;align-items:end" onsubmit="return confirm('Lunasi seluruh sisa cicilan sekarang?')">@csrf<label>Metode<select name="method">{!! $methodSelect() !!}</select></label><button class="btn btn-secondary">Lunasi sekarang</button></form></div>
<div class="card form-card" style="margin-top:12px"><h2>Jadwalkan ulang (pelanggan kesulitan bayar)</h2><p class="muted">Sisa pokok dan margin dibagi ulang ke jumlah bulan baru. Tidak ada margin atau denda tambahan.</p>
<form method="post" action="{{ route('installments.restructure', $contract->id) }}" class="form-grid" style="grid-template-columns:1fr 1fr auto;align-items:end" onsubmit="return confirm('Jadwalkan ulang sisa cicilan?')">@csrf<label>Jumlah bulan baru<input type="number" name="new_months" min="1" max="60" required></label><label>Cicilan pertama jatuh tempo<input type="date" name="first_due_date" required></label><button class="btn btn-secondary">Jadwalkan ulang</button></form></div>
@endif

@if(in_array($contract->status, ['active', 'completed'], true))
<h2 style="margin-top:20px">Riwayat komunikasi</h2>
<div class="card form-card"><form method="post" action="{{ route('installments.communications', $contract->id) }}" class="form-grid" style="grid-template-columns:1fr 3fr auto;align-items:end">@csrf
<label>Saluran<select name="channel"><option value="whatsapp">WhatsApp</option><option value="phone">Telepon</option><option value="visit">Kunjungan</option><option value="other">Lainnya</option></select></label>
<label>Catatan<input name="note" required maxlength="500" placeholder="Contoh: janji bayar tanggal 20"></label><button class="btn btn-secondary">Catat</button></form></div>
<div class="card section-card" style="margin-top:8px"><div class="table-wrap"><table><thead><tr><th>WAKTU</th><th>SALURAN</th><th>CATATAN</th><th>OLEH</th></tr></thead><tbody>
@forelse($communications as $log)<tr><td>{{ \Illuminate\Support\Carbon::parse($log->occurred_at)->format('d/m/Y H:i') }}</td><td>{{ ['whatsapp' => 'WhatsApp', 'phone' => 'Telepon', 'visit' => 'Kunjungan', 'other' => 'Lainnya'][$log->channel] ?? $log->channel }}</td><td>{{ $log->note }}</td><td>{{ $log->user_name ?: '-' }}</td></tr>
@empty<tr><td colspan="4" class="muted">Belum ada catatan.</td></tr>@endforelse
</tbody></table></div></div>
@endif

@if($payments->isNotEmpty())
<h2 style="margin-top:20px">Riwayat pembayaran</h2>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>KWITANSI</th><th>JENIS</th><th>JUMLAH</th><th>DENDA</th><th>TANGGAL</th></tr></thead><tbody>
@foreach($payments as $payment)<tr><td><a target="_blank" href="{{ route('installments.receipt', [$contract->id, $payment->id]) }}">{{ $payment->receipt_number }}</a></td><td>{{ ['down_payment' => 'Uang muka', 'installment' => 'Cicilan', 'settlement' => 'Pelunasan'][$payment->kind] }}</td><td>{{ $rp($payment->amount) }}</td><td>{{ $rp($payment->fine_amount) }}</td><td>{{ \Illuminate\Support\Carbon::parse($payment->received_at)->format('d/m/Y H:i') }}</td></tr>@endforeach
</tbody></table></div></div>
@endif
@endsection
