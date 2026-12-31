<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px">
    <a class="btn btn-secondary" href="{{ route('community.index') }}">Forum</a>
    <a class="btn btn-secondary" href="{{ route('community.index', ['jenis' => 'feature']) }}">Usulan fitur</a>
    <a class="btn btn-secondary" href="{{ route('community.board') }}">Pengumuman, rilis & bug</a>
    <a class="btn btn-secondary" href="{{ route('community.library') }}">Perpustakaan</a>
    <a class="btn btn-secondary" href="{{ route('community.events') }}">Acara</a>
    <a class="btn btn-secondary" href="{{ route('community.rooms') }}">Ruang privat</a>
    <a class="btn btn-secondary" href="{{ route('community.ask') }}">Tanya AI</a>
    @php $unreadNotes = \Illuminate\Support\Facades\DB::table('community_notifications')->where('user_id', auth()->id())->whereNull('read_at')->count(); @endphp
    <a class="btn btn-secondary" href="{{ route('community.notifications') }}">Notifikasi @if($unreadNotes > 0)<span class="badge ok">{{ $unreadNotes }}</span>@endif</a>
    <a class="btn btn-primary" href="{{ route('community.create') }}">Tulis baru</a>
</div>
