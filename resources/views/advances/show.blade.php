@extends('layouts.app')
@section('title','Kasbon '.$advance->advance_number)
@section('crumb','Kasbon')
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.'); $label = ['active' => 'Berjalan', 'settled' => 'Lunas', 'cancelled' => 'Dibatalkan']; $balance = (float) $advance->amount - (float) $advance->repaid_total; $isOwner = ($currentRole->key ?? '') === 'owner'; @endphp
<div class="page-heading"><div><div class="eyebrow">KASBON</div><h1>{{ $advance->advance_number }} · {{ $employee->name }}</h1><p>{{ $label[$advance->status] }} · Jumlah {{ $rp($advance->amount) }} · Sisa {{ $advance->status === 'cancelled' ? '-' : $rp($balance) }} · Cicilan {{ $rp($advance->monthly_installment) }}/bulan</p></div>
<a class="btn btn-secondary" href="{{ route('advances.index') }}">Kembali</a></div>
@if(session('success'))<div class="alert success">{{ session('success') }}</div>@endif
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<div class="card section-card"><h2>Riwayat pelunasan</h2><div class="table-wrap"><table><thead><tr><th>TANGGAL</th><th>SUMBER</th><th class="text-right">JUMLAH</th></tr></thead><tbody>
@forelse($repayments as $repayment)<tr><td>{{ \Illuminate\Support\Carbon::parse($repayment->paid_on)->format('d M Y') }}</td><td>{{ $repayment->source === 'payroll' ? 'Potong gaji '.($payrollPeriods[$repayment->payroll_item_id] ?? '') : 'Bayar langsung' }}</td><td class="money text-right">{{ $rp($repayment->amount) }}</td></tr>
@empty<tr><td colspan="3" class="muted">Belum ada pelunasan.</td></tr>@endforelse</tbody></table></div></div>
@if($advance->status === 'active')
<div class="card form-card" style="margin-top:12px"><h2>Catat pelunasan langsung</h2><p class="muted">Untuk karyawan yang membayar tunai atau transfer di luar potong gaji.</p>
<form method="post" action="{{ route('advances.repay', $advance->id) }}" class="form-grid" style="grid-template-columns:repeat(4,1fr);align-items:end">@csrf
<label>Jumlah (Rp)<input type="number" name="amount" min="1" max="{{ $balance }}" step="1" required value="{{ (int) $balance }}"></label>
<label>Diterima ke<select name="method"><option value="cash">Kas tunai</option><option value="bank_transfer">Rekening bank</option></select></label>
<label>Tanggal<input type="date" name="paid_on" required max="{{ $today }}" value="{{ $today }}"></label>
<div class="form-actions"><button class="btn btn-primary">Catat</button></div></form></div>
@if($isOwner && $repayments->isEmpty())
<form method="post" action="{{ route('advances.cancel', $advance->id) }}" class="card form-card" style="margin-top:12px;display:flex;gap:12px;align-items:end" onsubmit="return confirm('Batalkan kasbon ini? Jurnal pencairan akan dibalik.')">@csrf
<label style="flex:1">Alasan pembatalan<input name="reason" required minlength="3" maxlength="500"></label><button class="btn btn-secondary">Batalkan kasbon</button></form>
@endif
@endif
@endsection
