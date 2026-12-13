@extends('layouts.app')
@section('title','Sewa baru')
@section('crumb','Sewa alat')
@section('content')
<div class="page-heading"><div><div class="eyebrow">SEWA ALAT</div><h1>Sewa baru</h1><p>Sistem menolak unit yang bentrok dengan pesanan atau sewa lain pada rentang waktu yang sama.</p></div><a class="btn btn-secondary" href="{{ route('rentals.index') }}">Kembali</a></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
<form method="post" action="{{ route('rentals.store') }}" class="card form-card">@csrf
<div class="form-grid">
<label>Pelanggan terdaftar <span class="optional">opsional</span><select name="customer_id"><option value="">Peminjam umum</option>@foreach($customers as $customer)<option value="{{ $customer->id }}" @selected(old('customer_id') === $customer->id)>{{ $customer->name }}</option>@endforeach</select></label>
<label>Nama peminjam (jika belum terdaftar)<input name="renter_name" maxlength="160" value="{{ old('renter_name') }}"></label>
<label>Telepon / WhatsApp<input name="renter_phone" maxlength="40" value="{{ old('renter_phone') }}"></label>
<label>Jaminan <span class="optional">KTP, SIM, dll.</span><input name="collateral" maxlength="255" value="{{ old('collateral') }}"></label>
<label>Waktu ambil<input type="datetime-local" name="starts_at" required value="{{ old('starts_at', $now) }}"></label>
<label>Rencana kembali<input type="datetime-local" name="due_at" required value="{{ old('due_at') }}"></label>
<label>Dasar tarif<select name="rate_basis"><option value="auto">Otomatis (termurah)</option><option value="hour" @selected(old('rate_basis') === 'hour')>Per jam</option><option value="day" @selected(old('rate_basis') === 'day')>Per hari</option><option value="week" @selected(old('rate_basis') === 'week')>Per minggu</option></select></label>
<label>Diskon (Rp)<input type="number" name="discount" min="0" step="any" value="{{ old('discount', 0) }}"></label>
</div>
<h2 style="margin-top:24px">Pilih unit alat</h2>
@if($units->isEmpty())<p class="muted">Belum ada unit tersedia. Tambahkan alat dan unit di Daftar alat.</p>@endif
<div class="table-wrap"><table><thead><tr><th></th><th>ALAT</th><th>UNIT</th><th>JAM</th><th>HARI</th><th>MINGGU</th><th>DEPOSIT</th></tr></thead><tbody>
@foreach($units as $unit)
<tr><td><input type="checkbox" name="units[]" value="{{ $unit->id }}" @checked(in_array($unit->id, (array) old('units', [])))></td><td>{{ $unit->name }}</td><td>{{ $unit->unit_code }}</td>
<td>{{ $unit->rate_hour ? number_format((float) $unit->rate_hour, 0, ',', '.') : '-' }}</td><td>{{ $unit->rate_day ? number_format((float) $unit->rate_day, 0, ',', '.') : '-' }}</td><td>{{ $unit->rate_week ? number_format((float) $unit->rate_week, 0, ',', '.') : '-' }}</td><td>{{ number_format((float) $unit->deposit_amount, 0, ',', '.') }}</td></tr>
@endforeach
</tbody></table></div>
<div class="form-grid" style="margin-top:16px">
<label>Catatan<textarea name="notes" rows="2" maxlength="2000">{{ old('notes') }}</textarea></label>
<label><span><input type="checkbox" name="pickup_now" value="1" @checked(old('pickup_now')) onchange="document.getElementById('r-pay').style.display=this.checked?'grid':'none'"> Alat langsung diambil sekarang (bayar sewa + deposit)</span></label>
</div>
<div id="r-pay" class="form-grid" style="display:{{ old('pickup_now') ? 'grid' : 'none' }}">
<label>Metode bayar<select name="payment_method"><option value="cash" @selected(old('payment_method') === 'cash')>Tunai (butuh shift terbuka)</option><option value="bank_transfer" @selected(old('payment_method') === 'bank_transfer')>Transfer / QRIS</option></select></label>
<label>Kondisi alat saat diserahkan<textarea name="pickup_condition_note" rows="2" maxlength="2000" placeholder="Contoh: lengkap dengan tas, lecet kecil di sisi kiri">{{ old('pickup_condition_note') }}</textarea></label>
</div>
<div class="form-actions"><button class="btn btn-primary">Simpan sewa</button></div></form>
@endsection
