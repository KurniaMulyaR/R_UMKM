@extends('layouts.app')
@section('title','Payroll '.$run->period_key)
@section('crumb','Payroll')
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.'); $label = ['draft' => 'Draft', 'posted' => 'Diposting', 'paid' => 'Dibayar']; $isOwner = ($currentRole->key ?? '') === 'owner'; $taxOn = $settings['bpjs_enabled'] || $settings['pph21_enabled']; $kindLabel = ['bpjs_kesehatan' => 'BPJS Kesehatan', 'bpjs_ketenagakerjaan' => 'BPJS Ketenagakerjaan', 'pph21' => 'PPh 21']; @endphp
<div class="page-heading"><div><div class="eyebrow">PAYROLL</div><h1>Periode {{ $run->period_key }}</h1><p>{{ $label[$run->status] }} · Total gaji bersih {{ $rp($run->total_net) }}</p></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap"><a class="btn btn-secondary" href="{{ route('payroll.export', $run->id) }}">Ekspor CSV pajak dan BPJS</a><a class="btn btn-secondary" href="{{ route('payroll.index') }}">Kembali</a></div></div>
@if(count($belowMinimum) > 0)<div class="card section-card" style="border-left:4px solid #d97706"><b>Gaji pokok di bawah upah minimum yang diisi:</b> {{ implode(', ', $belowMinimum) }}. Periksa UMK/UMP daerah Anda.</div>@endif
@if($run->status === 'draft')
<form method="post" action="{{ route('payroll.items.update', $run->id) }}" class="card section-card">@csrf @method('put')
    <div class="table-wrap"><table>
        <thead><tr><th>KARYAWAN</th><th class="text-right">POKOK</th><th class="text-right">TUNJANGAN</th><th>BONUS</th><th>POTONGAN</th><th>KASBON</th>@if($taxOn)<th class="text-right">BPJS KARYAWAN</th><th>PPH 21</th>@endif<th>CATATAN</th><th class="text-right">BERSIH</th></tr></thead><tbody>
        @foreach($items as $i)
            <tr><td class="td-main">{{ $i->employee_name }}<span class="td-sub">{{ $i->position }}</span></td><td class="money text-right">{{ $rp($i->base_salary) }}</td><td class="money text-right">{{ $rp($i->allowance) }}</td>
                <td><input type="number" min="0" step="1" name="items[{{ $i->id }}][bonus]" value="{{ (int) $i->bonus }}" style="width:110px"></td>
                <td><input type="number" min="0" step="1" name="items[{{ $i->id }}][deduction]" value="{{ (int) $i->deduction }}" style="width:110px"></td>
                <td><input type="number" min="0" step="1" name="items[{{ $i->id }}][advance]" value="{{ (int) $i->advance_deduction }}" style="width:110px" @disabled(($outstanding[$i->employee_id] ?? 0) <= 0)>@if(($outstanding[$i->employee_id] ?? 0) > 0)<span class="td-sub">Sisa {{ $rp($outstanding[$i->employee_id]) }}</span>@endif</td>
                @if($taxOn)<td class="money text-right">{{ $rp($i->bpjs_kes_employee + $i->bpjs_jht_employee + $i->bpjs_jp_employee) }}</td>
                <td><input type="number" min="0" step="1" name="items[{{ $i->id }}][pph21]" value="{{ $i->pph21_override !== null ? (int) $i->pph21_override : '' }}" placeholder="{{ (int) $i->pph21 }}" style="width:110px" @disabled(! $settings['pph21_enabled'])><span class="td-sub">{{ $i->pph21_method === 'ter' ? 'TER '.rtrim(rtrim(number_format((float) $i->pph21_rate, 2, ',', ''), '0'), ',').'%' : ($i->pph21_method === 'pasal17' ? 'Pasal 17 (Des)' : ($i->pph21_method === 'manual' ? 'Manual' : '')) }}@if($i->pph21_override === null && $i->pph21_method) · otomatis {{ $rp($i->pph21) }}@endif</span>@if($i->tax_warning)<span class="td-sub" style="color:#b45309">{{ $i->tax_warning }}</span>@endif</td>@endif
                <td><input name="items[{{ $i->id }}][notes]" maxlength="255" value="{{ $i->notes }}"></td><td class="money text-right">{{ $rp($i->net_pay) }}</td></tr>
        @endforeach
        </tbody></table></div>
    <div class="form-actions"><button class="btn btn-secondary">Simpan rincian</button></div>
</form>
<div style="display:flex;gap:8px;margin-top:12px;flex-wrap:wrap">
 @if($taxOn)<form method="post" action="{{ route('payroll.recalculate', $run->id) }}">@csrf<button class="btn btn-secondary">Hitung ulang BPJS dan PPh 21</button></form>@endif
    <form method="post" action="{{ route('attendance.payroll.fill', $run->id) }}" onsubmit="return confirm('Isi bonus dan potongan dari absensi? Isian bonus dan potongan yang ada akan ditimpa.')">@csrf<button class="btn btn-secondary">Isi dari absensi</button></form>
    @if($isOwner)<form method="post" action="{{ route('payroll.post', $run->id) }}" onsubmit="return confirm('Posting payroll ke jurnal? Rincian tidak bisa diubah lagi.')">@csrf<button class="btn btn-primary">Posting ke jurnal</button></form>@endif
    <form method="post" action="{{ route('payroll.destroy', $run->id) }}" onsubmit="return confirm('Hapus draft ini?')">@csrf @method('delete')<button class="btn btn-secondary">Hapus draft</button></form>
</div>
@else
<div class="card section-card"><div class="table-wrap"><table>
    <thead><tr><th>KARYAWAN</th><th class="text-right">POKOK</th><th class="text-right">TUNJANGAN</th><th class="text-right">BONUS</th><th class="text-right">POTONGAN</th><th class="text-right">KASBON</th>@if($taxOn)<th class="text-right">BPJS</th><th class="text-right">PPH 21</th>@endif<th class="text-right">BERSIH</th><th></th></tr></thead><tbody>
    @foreach($items as $i)
        <tr><td class="td-main">{{ $i->employee_name }}</td><td class="money text-right">{{ $rp($i->base_salary) }}</td><td class="money text-right">{{ $rp($i->allowance) }}</td><td class="money text-right">{{ $rp($i->bonus) }}</td>
            <td class="money text-right">{{ $rp($i->deduction) }}</td><td class="money text-right">{{ $rp($i->advance_deduction) }}</td>@if($taxOn)<td class="money text-right">{{ $rp($i->bpjs_kes_employee + $i->bpjs_jht_employee + $i->bpjs_jp_employee) }}</td><td class="money text-right">{{ $rp($i->pph21) }}</td>@endif<td class="money text-right">{{ $rp($i->net_pay) }}</td><td><a href="{{ route('payroll.slip', [$run->id, $i->id]) }}" target="_blank">Slip</a></td></tr>
    @endforeach
    </tbody></table></div></div>
@if($liabilities['bpjs_kesehatan'] + $liabilities['bpjs_ketenagakerjaan'] + $liabilities['pph21'] > 0)
<div class="card section-card"><h2>Setoran BPJS dan PPh 21</h2><p class="muted">Tenggat umumnya tanggal 10 (BPJS Kesehatan dan PPh 21) dan 15 (BPJS Ketenagakerjaan) bulan berikutnya. Iuran perusahaan Rp {{ number_format($liabilities['bpjs_company'], 0, ',', '.') }} sudah masuk beban BPJS.</p>
<div class="table-wrap"><table><thead><tr><th>JENIS</th><th class="text-right">JUMLAH</th><th>JATUH TEMPO</th><th>STATUS</th></tr></thead><tbody>
@foreach($kindLabel as $kind => $label)
    @if($liabilities[$kind] > 0)
    @php $paidRow = $remittances[$kind] ?? null; @endphp
    <tr><td class="td-main">{{ $label }}</td><td class="money text-right">{{ $rp($liabilities[$kind]) }}</td><td>{{ \Illuminate\Support\Carbon::parse($dueDates[$kind])->format('d M Y') }}</td>
        <td>@if($paidRow)<span class="status">Disetor {{ \Illuminate\Support\Carbon::parse($paidRow->paid_on)->format('d M Y') }}</span>@elseif($isOwner)
            <form method="post" action="{{ route('payroll.remit', $run->id) }}" style="display:flex;gap:6px;flex-wrap:wrap">@csrf<input type="hidden" name="kind" value="{{ $kind }}">
                <select name="method"><option value="cash">Kas tunai</option><option value="bank_transfer">Rekening bank</option></select><input name="reference" maxlength="120" placeholder="No. referensi (opsional)"><button class="btn btn-secondary">Catat setoran</button></form>
            @else<span class="status pending">Belum disetor</span>@endif</td></tr>
    @endif
@endforeach
</tbody></table></div></div>
@endif
@if($run->status === 'posted' && $isOwner)
<form method="post" action="{{ route('payroll.pay', $run->id) }}" class="card section-card" style="display:flex;gap:12px;align-items:end;flex-wrap:wrap">@csrf
    <label style="max-width:220px">Dibayar dari<select name="method"><option value="cash">Kas tunai</option><option value="bank_transfer">Rekening bank</option></select></label>
    <button class="btn btn-primary">Catat pembayaran</button>
</form>
@elseif($run->status === 'paid')<p class="muted">Dibayar {{ $run->payment_method === 'cash' ? 'tunai' : 'via bank' }} pada {{ \Illuminate\Support\Carbon::parse($run->paid_at)->format('d M Y') }}.</p>@endif
@endif
@endsection
