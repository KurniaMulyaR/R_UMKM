@extends('layouts.app')
@section('title','Pratinjau import')
@section('crumb','Import & ekspor')
@section('content')
<div class="page-heading"><div><div class="eyebrow">IMPORT {{ strtoupper($typeLabel) }}</div><h1>{{ $batch->filename }}</h1>
<p>{{ $batch->total_rows }} baris dibaca: {{ $batch->valid_rows }} valid, {{ $batch->error_rows }} bermasalah.
@if($batch->status === 'preview') Belum ada yang tersimpan. Hanya baris valid yang akan diimpor; baris bermasalah dilewati.@endif</p></div></div>
@if($errors->any())<p class="field-error" style="margin-bottom:12px">{{ $errors->first() }}</p>@endif
@if($batch->status === 'completed' && $result)
<div class="card form-card" style="margin-bottom:20px"><h2>Import selesai</h2>
<p>{{ $result['created'] ?? 0 }} data dibuat, {{ $result['skipped'] ?? 0 }} baris dilewati.</p>
@if($batch->error_rows > 0)<p><a class="btn btn-secondary" href="{{ route('data-transfer.errors', $batch->id) }}">Unduh baris bermasalah (CSV)</a></p>@endif
<p><a class="btn btn-primary" href="{{ route('data-transfer.index') }}">Kembali</a></p></div>
@elseif($batch->status === 'preview')
<div class="card form-card" style="margin-bottom:20px"><div class="form-actions">
@if($batch->valid_rows > 0)<form method="post" action="{{ route('data-transfer.approve', $batch->id) }}" style="display:inline">@csrf<button class="btn btn-primary">Simpan {{ $batch->valid_rows }} baris valid</button></form>@endif
<form method="post" action="{{ route('data-transfer.cancel', $batch->id) }}" style="display:inline">@csrf<button class="btn btn-secondary">Batalkan</button></form>
@if($batch->error_rows > 0)<a class="btn btn-secondary" href="{{ route('data-transfer.errors', $batch->id) }}">Unduh baris bermasalah (CSV)</a>@endif</div></div>
@endif
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>BARIS</th>@foreach($columns as $label)<th>{{ strtoupper($label) }}</th>@endforeach<th>CATATAN</th></tr></thead><tbody>
@foreach($rows as $row)
<tr><td>{{ $row['line'] }}</td>@foreach($columns as $key => $label)<td>{{ $row['data'][$key] ?? '' }}</td>@endforeach
<td>@foreach($row['errors'] as $message)<span class="field-error">{{ $message }}</span> @endforeach @foreach($row['notes'] as $note)<span class="muted">{{ $note }}</span> @endforeach @if($row['errors'] === [] && $row['notes'] === [])OK @endif</td></tr>
@endforeach
</tbody></table></div>
@if($hidden > 0)<p class="muted" style="padding:12px">{{ $hidden }} baris lain tidak ditampilkan di pratinjau.</p>@endif</div>
@endsection
