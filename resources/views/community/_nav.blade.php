<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px">
    <a class="btn btn-secondary" href="{{ route('community.index') }}">Forum</a>
    <a class="btn btn-secondary" href="{{ route('community.index', ['jenis' => 'feature']) }}">Usulan fitur</a>
    <a class="btn btn-secondary" href="{{ route('community.board') }}">Pengumuman, rilis & bug</a>
    <a class="btn btn-secondary" href="{{ route('community.library') }}">Perpustakaan</a>
    <a class="btn btn-secondary" href="{{ route('community.events') }}">Acara</a>
    <a class="btn btn-secondary" href="{{ route('community.rooms') }}">Ruang privat</a>
    <a class="btn btn-secondary" href="{{ route('community.ask') }}">Tanya AI</a>
    <a class="btn btn-primary" href="{{ route('community.create') }}">Tulis baru</a>
</div>
