@extends('layouts.platform')
@section('title','Moderasi komunitas')
@section('content')
<div class="page-heading"><div><div class="eyebrow">PANEL MASTER</div><h1>Moderasi komunitas</h1><p>Laporan anggota, usulan fitur, dan pengumuman resmi.</p></div></div>
<div class="card section-card" style="margin-bottom:20px"><h2>Laporan terbuka ({{ $reports->count() }})</h2><div class="table-wrap"><table><thead><tr><th>ISI</th><th>ALASAN</th><th>STATUS</th><th></th></tr></thead><tbody>
@forelse($reports as $r)<tr><td>{{ $r->excerpt }}@if($r->post_id)<br><a href="{{ route('community.show', $r->post_id) }}" target="_blank" rel="noopener">Buka</a>@endif</td><td>{{ $r->reason }}</td><td>{{ $r->subject_status }}</td>
<td><form method="post" action="{{ route('platform.community.report', $r->id) }}" style="display:flex;gap:6px">@csrf
    <button class="btn btn-secondary" name="action" value="hide">Sembunyikan</button><button class="btn btn-secondary" name="action" value="dismiss">Abaikan</button></form></td></tr>
@empty<tr><td colspan="4">Tidak ada laporan.</td></tr>@endforelse</tbody></table></div></div>
<div class="card section-card" style="margin-bottom:20px"><h2>Usulan fitur</h2><div class="table-wrap"><table><thead><tr><th>USULAN</th><th>SUARA</th><th>STATUS</th></tr></thead><tbody>
@forelse($features as $f)<tr><td><a href="{{ route('community.show', $f->id) }}" target="_blank" rel="noopener">{{ $f->title }}</a></td><td>{{ $f->vote_count }}</td>
<td><form method="post" action="{{ route('platform.community.post', $f->id) }}" style="display:flex;gap:6px">@csrf @method('PATCH')<select name="feature_status">@foreach($featureStates as $k => $l)<option value="{{ $k }}" @selected($f->feature_status === $k)>{{ $l }}</option>@endforeach</select><button class="btn btn-secondary">Simpan</button></form></td></tr>
@empty<tr><td colspan="3">Belum ada usulan.</td></tr>@endforelse</tbody></table></div></div>
<div class="card form-card"><h2>Terbitkan pengumuman</h2><form method="post" action="{{ route('platform.community.announcements.store') }}">@csrf
    <div class="form-grid"><label>Jenis<select name="kind">@foreach($kinds as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></label>
        <label>Status bug <span class="optional">khusus bug</span><select name="state">@foreach($bugStates as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></label>
        <label>Judul<input name="title" required maxlength="160"></label></div>
    <label>Isi<textarea name="body" rows="4" required maxlength="4000"></textarea></label><div class="form-actions"><button class="btn btn-primary">Terbitkan</button></div></form>
    <div class="table-wrap" style="margin-top:12px"><table><tbody>@foreach($announcements as $a)<tr><td>{{ $kinds[$a->kind] ?? $a->kind }}</td><td>{{ $a->title }}</td><td>
        <form method="post" action="{{ route('platform.community.announcements.update', $a->id) }}" style="display:flex;gap:6px">@csrf @method('PATCH')
            <input type="hidden" name="is_published" value="{{ $a->is_published ? 0 : 1 }}">@if($a->kind === 'known_bug')<select name="state">@foreach($bugStates as $k => $l)<option value="{{ $k }}" @selected($a->state === $k)>{{ $l }}</option>@endforeach</select>@endif
            <button class="btn btn-secondary">{{ $a->is_published ? 'Sembunyikan' : 'Tampilkan' }} / simpan</button></form></td></tr>@endforeach</tbody></table></div></div>
<div class="card form-card"><h2>Perpustakaan: menunggu pemeriksaan ({{ $pendingResources->count() }})</h2>
@forelse($pendingResources as $r)<div style="border-top:1px solid #eee;padding:8px 0"><b>{{ $r->title }}</b> <small>{{ $resourceKinds[$r->kind] ?? $r->kind }} · {{ $r->author_name }} ({{ $r->business_name }})</small>
    <div>{{ $r->description }}</div>@if($r->body)<div style="white-space:pre-line;max-height:160px;overflow:auto;background:#f6f6f6;padding:8px;border-radius:6px">{{ $r->body }}</div>@endif @if($r->url)<div><a href="{{ $r->url }}" target="_blank" rel="noopener noreferrer nofollow">{{ $r->url }}</a></div>@endif
    <form method="post" action="{{ route('platform.community.resources.review', $r->id) }}" style="display:flex;gap:6px;margin-top:6px">@csrf<input name="note" placeholder="Alasan (wajib bila ditolak)" maxlength="300" style="flex:1">
        <button class="btn btn-primary" name="action" value="approve">Setujui</button><button class="btn btn-secondary" name="action" value="reject">Tolak</button></form></div>
@empty<p class="optional">Tidak ada antrean.</p>@endforelse</div>
<div class="card form-card"><h2>Moderator pengguna senior</h2><p class="optional">Boleh menyembunyikan, memulihkan, dan mengunci tulisan. Tidak bisa menyematkan atau memberi balasan resmi.</p>
@foreach($moderators as $m)<div>{{ $m->name }} <form method="post" action="{{ route('platform.community.moderators.destroy', $m->id) }}" style="display:inline">@csrf @method('DELETE')<button class="btn btn-secondary">Cabut</button></form></div>@endforeach
@if($moderatorCandidates->isNotEmpty())<form method="post" action="{{ route('platform.community.moderators.store') }}" style="display:flex;gap:6px;margin-top:8px">@csrf
    <select name="user_id">@foreach($moderatorCandidates as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select><button class="btn btn-primary">Tunjuk moderator</button></form>@else<p class="optional">Belum ada kandidat Warga Senior.</p>@endif</div>
<div class="card form-card"><h2>Ruang privat</h2>
@forelse($rooms as $r)<div style="border-top:1px solid #eee;padding:8px 0"><b>{{ $r->name }}</b> <small>{{ $r->label }} · {{ $r->status === 'pending' ? 'menunggu' : 'aktif' }}</small><div>{{ $r->description }}</div>
    <form method="post" action="{{ route('platform.community.rooms.review', $r->id) }}" style="display:flex;gap:6px;margin-top:6px">@csrf<input name="note" placeholder="Alasan (wajib bila ditolak)" maxlength="300" style="flex:1">
        @if($r->status === 'pending')<button class="btn btn-primary" name="action" value="approve">Setujui</button><button class="btn btn-secondary" name="action" value="reject">Tolak</button>@else<button class="btn btn-secondary" name="action" value="close">Tutup ruang</button>@endif</form></div>
@empty<p class="optional">Belum ada permintaan ruang.</p>@endforelse</div>
<div class="card form-card"><h2>Acara komunitas</h2><form method="post" action="{{ route('platform.community.events.store') }}">@csrf
    <div class="form-grid"><label>Jenis<select name="kind">@foreach($eventKinds as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></label>
        <label>Judul<input name="title" required maxlength="160"></label><label>Mulai (WIB)<input type="datetime-local" name="starts_at" required></label>
        <label>Kota <span class="optional">wajib untuk kopdar</span><input name="city" maxlength="80"></label><label>Tempat<input name="venue" maxlength="200"></label>
        <label>Tautan https <span class="optional">wajib untuk daring</span><input name="link" maxlength="300"></label><label>Kuota<input type="number" name="capacity" min="1" max="5000"></label></div>
    <label>Deskripsi<textarea name="description" rows="3" required maxlength="2000"></textarea></label><div class="form-actions"><button class="btn btn-primary">Jadwalkan</button></div></form>
    <div class="table-wrap" style="margin-top:12px"><table><tbody>@foreach($events as $e)<tr><td>{{ $e->title }}</td><td>{{ \Illuminate\Support\Carbon::parse($e->starts_at)->format('d M Y H:i') }}</td><td>{{ $e->status }}</td><td>@if($e->status === 'scheduled')<form method="post" action="{{ route('platform.community.events.cancel', $e->id) }}">@csrf<button class="btn btn-secondary">Batalkan</button></form>@endif</td></tr>@endforeach</tbody></table></div></div>
@endsection
