@extends('layouts.app')
@section('title','Media sosial')
@section('crumb','Media sosial')
@section('content')
@php $labels = \App\Support\SocialPlanner::PLATFORMS; $statuses = \App\Support\SocialPlanner::STATUSES;
  $start = $month->copy()->startOfMonth(); $offset = ($start->dayOfWeekIso - 1); $days = $month->daysInMonth; @endphp
<div class="page-heading"><div><div class="eyebrow">PROMOSI</div><h1>Media sosial</h1><p>Buat konten dari katalog, jadwalkan, lalu bagikan ke Instagram, Facebook, Threads, dan TikTok. Mode sekarang "Bagikan manual": sistem menyiapkan gambar, caption, dan tautan, kamu yang menekan tombol unggah di tiap aplikasi.</p></div><a class="btn btn-primary" href="{{ route('social.create') }}">Buat konten</a></div>
@if(session('success'))<div class="alert success">{{ session('success') }}</div>@endif
@if($due->isNotEmpty())<div class="alert warning"><b>Waktunya posting:</b> @foreach($due as $post)<a href="{{ route('social.show', $post->id) }}">{{ $post->title }}</a>@if(! $loop->last), @endif @endforeach</div>@endif
<div class="card section-card" style="margin-bottom:12px"><div style="display:flex;justify-content:space-between;align-items:center;padding:14px"><a class="btn btn-secondary" href="{{ route('social.index', ['month' => $month->copy()->subMonth()->format('Y-m')]) }}">‹</a><b>{{ $month->translatedFormat('F Y') }}</b><a class="btn btn-secondary" href="{{ route('social.index', ['month' => $month->copy()->addMonth()->format('Y-m')]) }}">›</a></div>
<div style="display:grid;grid-template-columns:repeat(7,1fr);gap:4px;padding:0 14px 14px;font-size:12px">
@foreach(['Sen','Sel','Rab','Kam','Jum','Sab','Min'] as $name)<div class="muted" style="text-align:center">{{ $name }}</div>@endforeach
@for($i = 0; $i < $offset; $i++)<div></div>@endfor
@for($day = 1; $day <= $days; $day++)<div style="min-height:64px;border:1px solid #e3e9e6;border-radius:8px;padding:4px"><span class="muted">{{ $day }}</span>@foreach($byDay->get($day, collect()) as $post)<a href="{{ route('social.show', $post->id) }}" style="display:block;font-size:11px;margin-top:2px;overflow:hidden;white-space:nowrap;text-overflow:ellipsis">{{ $post->scheduledLocal->format('H:i') }} {{ $post->title }}</a>@endforeach</div>@endfor</div></div>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>KONTEN</th><th>JADWAL</th><th>PLATFORM</th><th>STATUS</th><th class="text-right">RESPONS</th><th></th></tr></thead><tbody>
@forelse($posts as $post)<tr><td>{{ $post->title }}<br><span class="muted">{{ $post->tracking_code }}</span></td><td>{{ $post->scheduledLocal ? $post->scheduledLocal->format('d M Y H:i') : '-' }}</td>
<td>@foreach($post->targets as $target){{ $labels[$target->platform]['label'] }}: {{ ['pending' => 'menunggu', 'published' => 'terbit', 'failed' => 'gagal', 'skipped' => 'dilewati'][$target->status] }}@if(! $loop->last)<br>@endif @endforeach</td><td>{{ $statuses[$post->status] }}</td><td class="text-right">{{ $post->engagement }}</td><td><a class="btn btn-secondary" href="{{ route('social.show', $post->id) }}">Buka</a></td></tr>
@empty<tr><td colspan="6" class="muted">Belum ada konten.</td></tr>@endforelse</tbody></table></div></div>
@if($top->isNotEmpty())<div class="card form-card" style="margin-top:12px"><h2>Produk paling ditanggapi</h2>@foreach($top as $row)<div style="display:flex;justify-content:space-between;padding:4px 0"><span>{{ $row->name }}</span><b>{{ (int) $row->engagement }}</b></div>@endforeach</div>@endif
@endsection
