@extends('layouts.app')
@section('title','Halaman dan blog')
@section('crumb','Halaman dan blog')
@section('content')
<div class="page-heading"><div><div class="eyebrow">TOKO ONLINE</div><h1>Halaman tambahan dan blog</h1><p>Tulis halaman (mis. Tentang Kami, Cara Pesan) atau artikel blog agar toko lebih mudah ditemukan di Google. Isi berupa teks biasa; pisahkan paragraf dengan baris kosong, awali paragraf dengan "## " untuk subjudul.</p></div>
    <a class="btn btn-secondary" href="{{ route('site.edit') }}">Kembali ke halaman toko</a></div>
@if($errors->any())<div class="alert">{{ $errors->first() }}</div>@endif
<div class="card form-card" style="margin-bottom:20px"><h2>{{ $editing ? 'Ubah' : 'Tulis baru' }}</h2>
    <form method="post" action="{{ $editing ? route('site.pages.update', $editing->id) : route('site.pages.store') }}">@csrf @if($editing) @method('PUT') @endif
        <label>Jenis<select name="type"><option value="page" @selected(old('type', $editing->type ?? 'page') === 'page')>Halaman</option><option value="post" @selected(old('type', $editing->type ?? '') === 'post')>Artikel blog</option></select></label>
        <label>Judul<input name="title" required maxlength="150" value="{{ old('title', $editing->title ?? '') }}"></label>
        <label>Alamat halaman <span class="optional">huruf kecil dan tanda hubung, kosongkan untuk otomatis dari judul</span><input name="slug" maxlength="80" value="{{ old('slug', $editing->slug ?? '') }}"></label>
        <label>Ringkasan <span class="optional">tampil di daftar blog dan Google</span><input name="excerpt" maxlength="200" value="{{ old('excerpt', $editing->excerpt ?? '') }}"></label>
        <label>Isi<textarea name="body" rows="12" required maxlength="20000">{{ old('body', $editing->body ?? '') }}</textarea></label>
        <label><input type="checkbox" name="is_published" value="1" @checked(old('is_published', $editing->is_published ?? false))> Publikasikan</label>
        <div class="form-actions"><button class="btn btn-primary">Simpan</button>@if($editing)<a class="btn btn-secondary" href="{{ route('site.pages') }}">Batal</a>@endif</div></form></div>
<div class="card section-card"><div class="table-wrap"><table><thead><tr><th>JUDUL</th><th>JENIS</th><th>STATUS</th><th></th></tr></thead><tbody>
    @forelse($pages as $p)<tr><td><a class="td-main" href="{{ route('site.pages', ['edit' => $p->id]) }}">{{ $p->title }}</a><br><small>/halaman/{{ $p->slug }}</small></td><td>{{ $p->type === 'post' ? 'Artikel' : 'Halaman' }}</td><td>{{ $p->is_published ? 'Terbit' : 'Draf' }}</td>
        <td>@if($p->is_published)<a class="btn btn-secondary" href="{{ route('catalog.page', [$tenant->slug, $p->slug]) }}" target="_blank" rel="noopener">Lihat</a>@endif
            <form method="post" action="{{ route('site.pages.destroy', $p->id) }}" style="display:inline" onsubmit="return confirm('Hapus?')">@csrf @method('DELETE')<button class="btn btn-secondary">Hapus</button></form></td></tr>
    @empty<tr><td colspan="4"><div class="empty-state"><b>Belum ada halaman</b></div></td></tr>@endforelse</tbody></table></div></div>
@endsection
