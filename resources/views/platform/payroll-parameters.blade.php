@extends('layouts.platform')
@section('title','Parameter pajak dan BPJS')
@section('content')
<div class="page-heading"><div><div class="eyebrow">PANEL MASTER</div><h1>Parameter pajak dan BPJS</h1><p>Tabel TER, PTKP, tarif Pasal 17, dan iuran BPJS yang dipakai payroll semua toko. Ubah bila peraturan berubah; cocokkan dulu dengan konsultan pajak. Setiap perubahan tercatat di log audit.</p></div></div>
@foreach($rows as $key => $row)
<div class="card form-card" style="margin-bottom:16px"><h2>{{ $key }} @if($row['overridden'])<span class="status pending">Ditimpa</span>@else<span class="status">Bawaan</span>@endif</h2>
    <form method="post" action="{{ route('platform.payroll.update', $key) }}">@csrf @method('put')
        <label>Nilai (JSON)<textarea name="value" rows="10" style="font-family:monospace;font-size:12px" required>{{ old('value', $row['json']) }}</textarea></label>
        <label>Alasan perubahan<input name="reason" required minlength="5" maxlength="255" placeholder="Mis. PMK baru, batas upah JP naik"></label>
        <div class="form-actions"><button class="btn btn-primary">Simpan</button></div>
    </form>
    @if($row['overridden'])<form method="post" action="{{ route('platform.payroll.reset', $key) }}" onsubmit="return confirm('Kembalikan ke nilai bawaan?')" style="margin-top:8px">@csrf @method('delete')<input name="reason" required minlength="5" maxlength="255" placeholder="Alasan mengembalikan"><button class="btn btn-secondary">Kembalikan ke bawaan</button></form>@endif
</div>
@endforeach
@endsection
