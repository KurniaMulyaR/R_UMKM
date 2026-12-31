@extends('layouts.platform')
@section('title', 'Pemakaian per toko')
@section('content')
<div class="page-heading"><div><div class="eyebrow">ANALITIK</div><h1>Pemakaian AI dan WhatsApp bulan ini</h1><p>@if($priced)Biaya adalah perkiraan dari harga satuan di konfigurasi.@else Harga satuan belum diisi (AI_PRICE_INPUT_IDR_PER_M, AI_PRICE_OUTPUT_IDR_PER_M, WA_PRICE_PER_MESSAGE_IDR), jadi hanya jumlah yang tampil.@endif</p></div></div>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>TOKO</th><th>PAKET</th><th>PERTANYAAN AI</th><th>TOKEN MASUK/KELUAR</th><th>WA KELUAR</th>@if($priced)<th>PERKIRAAN BIAYA</th>@endif</tr></thead><tbody>
@forelse($rows as $r)<tr><td>{{ $r->name }}</td><td>{{ $r->plan }}</td><td>{{ $r->ai_requests }}</td><td>{{ number_format($r->input_tokens) }} / {{ number_format($r->output_tokens) }}</td><td>{{ $r->wa }}</td>@if($priced)<td>Rp {{ number_format($r->ai_cost + $r->wa_cost, 0, ',', '.') }}</td>@endif</tr>
@empty<tr><td colspan="6">Belum ada pemakaian bulan ini.</td></tr>@endforelse
</tbody></table></div></div>
@endsection
