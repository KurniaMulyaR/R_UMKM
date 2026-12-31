@extends('layouts.platform')
@section('title', 'Data pribadi (PDP)')
@section('content')
<div class="page-heading"><div><div class="eyebrow">DATA PRIBADI</div><h1>Permintaan hak data dan insiden</h1><p>Formulir publik di /hak-data. Insiden kebocoran wajib diberitahukan dalam 72 jam sejak terdeteksi.</p></div></div>
@if($errors->any())<div class="alert error">{{ $errors->first() }}</div>@endif
<div class="card section-card"><h2>Insiden kebocoran data</h2><div class="table-wrap"><table><thead><tr><th>INSIDEN</th><th>TERDETEKSI</th><th>BATAS PEMBERITAHUAN</th><th>STATUS</th><th></th></tr></thead><tbody>
@forelse($breaches as $b)<tr><td><b>{{ $b->title }}</b><br><small>{{ $b->tenant_name ?? 'Semua toko aktif' }}</small></td><td>{{ $b->detected_at }}</td><td>{{ $b->notify_deadline_at }}</td><td>{{ $b->status }}@if($b->notified_at) · {{ $b->notified_count }} toko @endif</td>
<td>@if($b->status === 'open')<form method="post" action="{{ route('platform.privacy.breaches.notify', $b->id) }}">@csrf<button class="btn btn-primary">Kirim pemberitahuan</button></form>@elseif($b->status === 'notified')<form method="post" action="{{ route('platform.privacy.breaches.close', $b->id) }}">@csrf<button class="btn btn-secondary">Tutup</button></form>@endif</td></tr>
@empty<tr><td colspan="5">Belum ada insiden.</td></tr>@endforelse</tbody></table></div>
<form method="post" action="{{ route('platform.privacy.breaches.store') }}" class="form-card">@csrf<h3>Catat insiden baru</h3>
<div class="form-grid"><label>Judul<input name="title" required maxlength="160"></label><label>Waktu terdeteksi (WIB)<input type="datetime-local" name="detected_at" required></label><label>ID toko terdampak <span class="optional">kosong = semua</span><input name="tenant_id"></label></div>
<label>Uraian (apa yang bocor, kapan, langkah penanganan)<textarea name="description" rows="4" required minlength="20" maxlength="3000"></textarea></label><div class="form-actions"><button class="btn btn-primary">Catat</button></div></form></div>
<div class="card section-card"><h2>Permintaan hak subjek data</h2><div class="table-wrap"><table><thead><tr><th>PEMOHON</th><th>JENIS</th><th>RINCIAN</th><th>BATAS</th><th>TINDAK LANJUT</th></tr></thead><tbody>
@forelse($requests as $r)<tr><td>{{ $r->requester_name }}<br><small>{{ $r->requester_contact }}@if($r->store_hint) · {{ $r->store_hint }}@endif</small></td><td>{{ $kinds[$r->kind] ?? $r->kind }}</td><td style="white-space:pre-line">{{ $r->details }}</td><td>{{ substr((string) $r->due_at, 0, 10) }}</td>
<td><form method="post" action="{{ route('platform.privacy.requests.update', $r->id) }}">@csrf @method('PATCH')<select name="status">@foreach($statuses as $k => $l)<option value="{{ $k }}" @selected($r->status === $k)>{{ $l }}</option>@endforeach</select><input name="handler_note" value="{{ $r->handler_note }}" placeholder="Catatan" maxlength="1000"><button class="btn btn-secondary">Simpan</button></form></td></tr>
@empty<tr><td colspan="5">Belum ada permintaan.</td></tr>@endforelse</tbody></table></div></div>
@endsection
