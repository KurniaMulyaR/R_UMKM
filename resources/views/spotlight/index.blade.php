@extends('layouts.app')
@section('title','Sorotan UMKM Terbaik')
@section('crumb','Sorotan UMKM')
@section('content')
<div class="page-heading"><div><div class="eyebrow">LAYANAN USAHA</div><h1>Sorotan UMKM Terbaik</h1>
    <p>R Tech menyorot toko yang tumbuh dan konsisten. Ikut bersifat sukarela dan tidak ada yang tampil tanpa persetujuan Anda untuk setiap campaign. Halaman publik: <a href="{{ route('spotlight.public') }}" target="_blank" rel="noopener">Toko Pilihan</a>.</p></div></div>

<div class="card form-card" style="margin-bottom:20px"><h2>Izin ikut sorotan</h2>
@if($active)
    <p>Izin aktif sejak {{ \Illuminate\Support\Carbon::parse($consent->granted_at)->format('d M Y') }}. Nama toko: {{ $consent->allow_name ? 'boleh' : 'tidak' }} · Cerita usaha: {{ $consent->allow_story ? 'boleh' : 'tidak' }} · Persentase pertumbuhan: {{ $consent->allow_growth ? 'boleh' : 'tidak' }}.
        @if($badge) <b>★ Lencana Toko Pilihan aktif di landing page Anda.</b>@endif</p>
    <form method="post" action="{{ route('spotlight.withdraw') }}" onsubmit="return confirm('Tarik izin? Materi Anda akan diturunkan.')">@csrf<button class="btn btn-secondary">Tarik izin</button></form>
@endif
    <form method="post" action="{{ route('spotlight.consent') }}" style="margin-top:12px">@csrf
        <p>{{ $consentText }}</p>
        <label style="flex-direction:row;gap:8px;align-items:center"><input type="checkbox" name="allow_name" value="1" @checked(old('allow_name', $consent->allow_name ?? true))> Boleh menampilkan nama toko (diperlukan agar bisa diundang)</label>
        <label style="flex-direction:row;gap:8px;align-items:center"><input type="checkbox" name="allow_story" value="1" @checked(old('allow_story', $consent->allow_story ?? false))> Boleh menampilkan cerita usaha di bawah</label>
        <label style="flex-direction:row;gap:8px;align-items:center"><input type="checkbox" name="allow_growth" value="1" @checked(old('allow_growth', $consent->allow_growth ?? false))> Boleh menampilkan persentase pertumbuhan omzet (bukan angka omzet)</label>
        <label>Cerita usaha <span class="optional">opsional, maks 600 karakter</span><textarea name="story" rows="3" maxlength="600">{{ old('story', $consent->story ?? '') }}</textarea></label>
        <label style="flex-direction:row;gap:8px;align-items:center"><input type="checkbox" name="agree" value="1"> Saya menyetujui pernyataan izin di atas.</label>
        <div class="form-actions"><button class="btn btn-primary">{{ $active ? 'Perbarui izin' : 'Berikan izin' }}</button></div>
    </form></div>

@if($assessment)
<div class="card form-card" style="margin-bottom:20px"><h2>Penilaian terakhir ({{ $assessment->period }})</h2>
    @if($assessment->status === 'ineligible')<p>{{ $assessment->reason }}</p>
    @else
    <p>Kelas: {{ $sizeClasses[$assessment->size_class] ?? $assessment->size_class }} · Skor: <b>{{ $assessment->score }}</b>/100 @if($assessment->rank_in_group) · Peringkat di kelompok Anda: <b>{{ $assessment->rank_in_group }}</b>@endif</p>
    <p class="optional">Skor = pertumbuhan omzet bersih (40), pelanggan berulang (25), konsistensi hari berjualan (20), kerapian stok dan pembukuan (15). Dinilai per jenis usaha dan kelas ukuran. Keputusan akhir ada pada tim R Tech.</p>
    @if($assessment->status === 'flagged')<p><b>Menunggu pemeriksaan manual:</b> @foreach(json_decode($assessment->flags, true) ?: [] as $flag){{ $flagLabels[$flag] ?? $flag }}@if(! $loop->last), @endif @endforeach</p>@endif
    @if($assessment->status === 'rejected')<p><b>Tidak dilanjutkan.</b> {{ $assessment->review_note }}</p>@endif
    @endif
    <form method="post" action="{{ route('spotlight.objection') }}">@csrf<label>Keberatan atas penilaian <span class="optional">opsional</span><textarea name="message" rows="2" minlength="10" maxlength="1000" required></textarea></label><button class="btn btn-secondary">Kirim keberatan</button></form>
    @foreach($objections as $o)<div class="card" style="padding:10px;margin-top:8px"><small>{{ \Illuminate\Support\Carbon::parse($o->created_at)->format('d M Y') }}</small> {{ $o->message }}@if($o->response)<br><b>Jawaban R Tech:</b> {{ $o->response }}@endif</div>@endforeach
</div>
@endif

@if($entries->isNotEmpty())
<div class="card form-card"><h2>Undangan campaign</h2>
@foreach($entries as $e)
    <div class="card" style="padding:12px;margin-bottom:10px"><b>{{ $e->title }}</b> · {{ $e->theme }} · <span class="badge ok">{{ ['invited' => 'Menunggu jawaban Anda', 'approved' => 'Disetujui, menunggu terbit', 'declined' => 'Ditolak', 'published' => 'Tayang', 'withdrawn' => 'Diturunkan'][$e->status] ?? $e->status }}</span>
        <div style="white-space:pre-line;margin:8px 0">{{ $e->caption }}</div>
        @if($e->material_source === 'ai')<p class="optional">Materi disusun AI hanya dari data yang Anda setujui. Periksa sebelum menyetujui.</p>@endif
        @if(in_array($e->status, ['approved', 'published'], true))<a class="btn btn-secondary" href="{{ route('spotlight.poster', $e->id) }}" target="_blank" rel="noopener">Poster siap cetak</a>@endif
        @foreach($rewards[$e->id] ?? [] as $r)<p><span class="badge ok">Hadiah</span> {{ $r->description }} <small>({{ $r->status === 'redeemed' ? 'sudah dipakai' : 'diberikan' }})</small></p>@endforeach
        @if($e->status === 'invited')<form method="post" action="{{ route('spotlight.respond', $e->id) }}" style="display:flex;gap:8px">@csrf<button class="btn btn-primary" name="decision" value="approve">Setujui materi</button><button class="btn btn-secondary" name="decision" value="decline">Tolak</button></form>@endif</div>
@endforeach</div>
@endif
@endsection
