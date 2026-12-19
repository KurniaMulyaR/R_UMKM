@extends('layouts.app')
@section('title','Kasbon karyawan')
@section('crumb','Kasbon')
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.'); $label = ['active' => 'Berjalan', 'settled' => 'Lunas', 'cancelled' => 'Dibatalkan']; @endphp
<div class="page-heading"><div><div class="eyebrow">SDM</div><h1>Kasbon karyawan</h1><p>Sisa kasbon berjalan {{ $rp($outstanding) }}. Cicilan dipotong otomatis dari payroll bulanan.</p></div></div>
@if(session('success'))<div class="alert success">{{ session('success') }}</div>@endif
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<div class="card form-card"><h2>Catat kasbon baru</h2>
<form method="post" action="{{ route('advances.store') }}" class="form-grid" style="grid-template-columns:repeat(3,1fr);align-items:end">@csrf
<label>Karyawan<select name="employee_id" required><option value="">Pilih karyawan</option>@foreach($employees as $employee)<option value="{{ $employee->id }}" @selected(old('employee_id') === $employee->id)>{{ $employee->name }}</option>@endforeach</select></label>
<label>Jumlah (Rp)<input type="number" name="amount" min="1" step="1" required value="{{ old('amount') }}"></label>
<label>Dicicil (bulan)<input type="number" name="installments" min="1" max="60" required value="{{ old('installments', 1) }}"></label>
<label>Dibayar dari<select name="method"><option value="cash">Kas tunai</option><option value="bank_transfer">Rekening bank</option></select></label>
<label>Tanggal<input type="date" name="advanced_on" required max="{{ $today }}" value="{{ old('advanced_on', $today) }}"></label>
<label>Catatan<input name="note" maxlength="255" value="{{ old('note') }}"></label>
<div class="form-actions"><button class="btn btn-primary">Cairkan kasbon</button></div></form></div>
<form method="get" class="card form-card" style="margin-top:12px"><label>Status<select name="status" onchange="this.form.submit()"><option value="">Semua</option>@foreach($label as $key => $text)<option value="{{ $key }}" @selected($status === $key)>{{ $text }}</option>@endforeach</select></label></form>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>NOMOR</th><th>KARYAWAN</th><th>TANGGAL</th><th class="text-right">JUMLAH</th><th class="text-right">CICILAN/BULAN</th><th class="text-right">SISA</th><th>STATUS</th></tr></thead><tbody>
@forelse($advances as $advance)
<tr><td><a class="td-main" href="{{ route('advances.show', $advance->id) }}">{{ $advance->advance_number }}</a></td><td>{{ $advance->employee_name }}</td><td>{{ \Illuminate\Support\Carbon::parse($advance->advanced_on)->format('d M Y') }}</td>
<td class="money text-right">{{ $rp($advance->amount) }}</td><td class="money text-right">{{ $rp($advance->monthly_installment) }}</td><td class="money text-right">{{ $advance->status === 'cancelled' ? '-' : $rp($advance->amount - $advance->repaid_total) }}</td>
<td><span class="status {{ $advance->status === 'active' ? 'pending' : '' }}">{{ $label[$advance->status] ?? $advance->status }}</span></td></tr>
@empty<tr><td colspan="7"><div class="empty-state"><div class="empty-icon">▤</div><b>Belum ada kasbon</b><span>Kasbon yang dicairkan akan tampil di sini.</span></div></td></tr>@endforelse
</tbody></table></div></div>
@endsection
