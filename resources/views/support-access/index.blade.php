@extends('layouts.app')
@section('title', 'Akses dukungan')
@section('crumb', 'Akses dukungan')
@section('content')
<div class="page-heading"><div><div class="eyebrow">PENGATURAN</div><h1>Akses tim dukungan R Kasir</h1><p>Tim dukungan hanya bisa masuk ke toko Anda bila Anda memberi izin, dengan tiket dan alasan, maksimal 60 menit per sesi. Semua tercatat di bawah.</p></div></div>
<div class="card form-card">
@if($grant)<p>Izin aktif sampai <b>{{ $grant->expires_at }}</b>.</p><form method="post" action="{{ route('support-access.revoke') }}">@csrf @method('DELETE')<button class="btn btn-secondary">Cabut izin sekarang</button></form>
@else<form method="post" action="{{ route('support-access.store') }}">@csrf<label>Beri izin selama (jam)<input type="number" name="hours" min="1" max="72" value="4" required></label><div class="form-actions"><button class="btn btn-primary">Beri izin</button></div></form>@endif</div>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>MULAI</th><th>PETUGAS</th><th>ALASAN</th><th>BERAKHIR</th></tr></thead><tbody>
@forelse($sessions as $s)<tr><td>{{ $s->started_at }}</td><td>{{ $s->admin_name }}</td><td>{{ $s->reason }}</td><td>{{ $s->ended_at ?? 'batas '.$s->expires_at }}</td></tr>@empty<tr><td colspan="4">Belum pernah ada sesi masuk.</td></tr>@endforelse
</tbody></table></div></div>
@endsection
