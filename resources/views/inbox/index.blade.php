@extends('layouts.app')
@section('title','Kotak masuk')
@section('crumb','Kotak masuk')
@section('content')
@php
    $rp = fn ($n) => 'Rp '.number_format((float) $n, 0, ',', '.');
    $query = fn (array $extra = []) => array_filter(array_merge(['status' => $status, 'label' => $label, 'channel' => $channel, 'mine' => $mine ? 1 : null], $extra), fn ($value) => $value !== null && $value !== '');
    $customerName = $selected ? ($customerNames[$selected->customer_id] ?? null) : null;
@endphp
<div class="page-heading"><div><div class="eyebrow">KOTAK MASUK</div><h1>Chat pelanggan</h1><p>Semua pesan WhatsApp masuk ke satu layar, terhubung dengan data pelanggan dan riwayat belinya.</p></div>
@if(($currentRole->key ?? '') === 'owner')<a class="btn btn-secondary" href="{{ route('inbox.settings') }}">Pengaturan WhatsApp</a>@endif</div>
@if(session('success'))<div class="alert success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert error">{{ $errors->first() }}</div>@endif
@unless($ready)<div class="alert" style="margin-bottom:12px">WhatsApp belum terhubung. @if(($currentRole->key ?? '') === 'owner')Isi kunci Cloud API di <a href="{{ route('inbox.settings') }}">Pengaturan WhatsApp</a>.@else Minta pemilik usaha menghubungkannya di Pengaturan WhatsApp.@endif</div>@endunless

<div style="display:grid;grid-template-columns:minmax(240px,300px) minmax(0,1fr) minmax(0,260px);gap:14px;align-items:start">
    <div class="card section-card" style="padding:0">
        <form method="get" style="display:flex;gap:6px;flex-wrap:wrap;padding:10px;border-bottom:1px solid var(--line,#e5e7eb)">
            <select name="status" onchange="this.form.submit()" aria-label="Status"><option value="open" @selected($status==='open')>Terbuka</option><option value="resolved" @selected($status==='resolved')>Selesai</option><option value="all" @selected($status==='all')>Semua</option></select>
            <select name="label" onchange="this.form.submit()" aria-label="Label"><option value="">Semua label</option>@foreach($labels as $key => $text)<option value="{{ $key }}" @selected($label===$key)>{{ $text }}</option>@endforeach</select>
            <select name="channel" onchange="this.form.submit()" aria-label="Kanal"><option value="">Semua kanal</option><option value="whatsapp" @selected($channel==='whatsapp')>WhatsApp</option><option value="instagram" @selected($channel==='instagram')>Instagram</option><option value="facebook" @selected($channel==='facebook')>Facebook</option><option value="comments" @selected($channel==='comments')>Komentar</option></select>
            <label style="display:flex;gap:4px;align-items:center"><input type="checkbox" name="mine" value="1" @checked($mine) onchange="this.form.submit()"> Punya saya</label>
        </form>
        <div id="conversation-list">
        @forelse($conversations as $conversation)
            <a href="{{ route('inbox.index', $query(['c' => $conversation->id])) }}" style="display:block;padding:10px 12px;border-bottom:1px solid var(--line,#e5e7eb);text-decoration:none;color:inherit;{{ $selected && $selected->id === $conversation->id ? 'background:rgba(0,0,0,.05)' : '' }}">
                <div style="display:flex;justify-content:space-between;gap:8px"><b>{{ $customerNames[$conversation->customer_id] ?? ($conversation->contact_name ?: '+'.$conversation->contact_id) }}</b>
                    @if($conversation->unread_count > 0)<span class="badge">{{ $conversation->unread_count }}</span>@endif</div>
                <div class="muted" style="font-size:.85em;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $conversation->last_message_preview }}</div>
                <div style="font-size:.78em;margin-top:2px">
                    @if($conversation->overdue)<span style="color:#b42318;font-weight:600">Terlambat dibalas</span> · @endif
                    {{ $channels[$conversation->channel] ?? $conversation->channel }} ·
                    @if($conversation->label){{ $labels[$conversation->label] ?? $conversation->label }} · @endif
                    {{ $conversation->last_message_at ? \Illuminate\Support\Carbon::parse($conversation->last_message_at)->locale('id')->diffForHumans() : '' }}
                </div>
            </a>
        @empty
            <div class="empty-state" style="padding:18px"><b>Belum ada chat</b><span>Pesan WhatsApp pelanggan akan muncul di sini.</span></div>
        @endforelse
        </div>
    </div>

    <div class="card section-card">
    @if($selected)
        <div class="section-title" style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap">@php $isComment = in_array($selected->channel, ['ig_comment', 'fb_comment'], true); @endphp<h2>{{ $customerName ?? ($selected->contact_name ?: '+'.$selected->contact_id) }} <span class="muted" style="font-size:.7em">{{ $channels[$selected->channel] ?? '' }}@if($selected->channel === 'whatsapp') +{{ $selected->contact_id }}@endif</span></h2>
            @if($selected->status === 'open')
                <form method="post" action="{{ route('inbox.resolve', $selected->id) }}">@csrf<button class="btn btn-secondary">Tandai selesai</button></form>
            @else
                <form method="post" action="{{ route('inbox.reopen', $selected->id) }}">@csrf<button class="btn btn-secondary">Buka lagi</button></form>
            @endif
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px">
            <form method="post" action="{{ route('inbox.label', $selected->id) }}">@csrf<select name="label" onchange="this.form.submit()" aria-label="Label chat"><option value="">Tanpa label</option>@foreach($labels as $key => $text)<option value="{{ $key }}" @selected($selected->label===$key)>{{ $text }}</option>@endforeach</select></form>
            <form method="post" action="{{ route('inbox.assign', $selected->id) }}">@csrf<select name="assigned_user_id" onchange="this.form.submit()" aria-label="Ditugaskan ke"><option value="">Belum ditugaskan</option>@foreach($staff as $person)<option value="{{ $person->id }}" @selected($selected->assigned_user_id===$person->id)>{{ $person->name }}</option>@endforeach</select></form>
            <span class="muted" style="align-self:center;font-size:.85em">
                @if($isComment)Balasan publik di bawah komentar
                @elseif($sendMode === 'free')Jendela balas bebas sampai {{ \Illuminate\Support\Carbon::parse($selected->last_inbound_at)->addHours(24)->timezone($currentTenant->timezone ?? 'Asia/Jakarta')->format('d M H:i') }}
                @elseif($sendMode === 'human_agent')Lewat 24 jam: balasan dikirim dengan tag Human Agent (sampai 7 hari)
                @elseif($sendMode === 'template')Jendela 24 jam sudah tutup: pakai template
                @else Jendela balas sudah tutup @endif
            </span>
        </div>
        <div id="thread" style="max-height:420px;overflow-y:auto;display:flex;flex-direction:column;gap:6px;padding:8px;background:rgba(0,0,0,.03);border-radius:8px">
            @foreach($messages as $message)
                <div style="max-width:78%;padding:8px 10px;border-radius:10px;white-space:pre-wrap;word-break:break-word;{{ $message->direction === 'in' ? 'align-self:flex-start;background:#fff' : 'align-self:flex-end;background:#dcf8c6' }}">@if($message->media_id || $message->media_url || $message->media_path)
                        @if($message->type === 'image' || $message->type === 'sticker')<a href="{{ route('inbox.media', $message->id) }}" target="_blank" rel="noopener"><img src="{{ route('inbox.media', $message->id) }}" alt="Gambar" loading="lazy" style="max-width:240px;max-height:240px;display:block;border-radius:6px;margin-bottom:4px"></a>
                        @elseif($message->type === 'audio')<audio controls preload="none" src="{{ route('inbox.media', $message->id) }}" style="max-width:240px"></audio>
                        @elseif($message->type === 'video')<video controls preload="none" src="{{ route('inbox.media', $message->id) }}" style="max-width:240px"></video>
                        @else<a href="{{ route('inbox.media', $message->id) }}" target="_blank" rel="noopener">Buka lampiran{{ $message->media_name ? ': '.$message->media_name : '' }}</a>@endif
                    @endif
                    {{ $message->body }}
                    <div class="muted" style="font-size:.72em;text-align:right">{{ \Illuminate\Support\Carbon::parse($message->created_at)->timezone($currentTenant->timezone ?? 'Asia/Jakarta')->format('d M H:i') }}@if($message->direction === 'out') · {{ $message->is_auto ? 'otomatis · ' : '' }}{{ ['sent' => 'terkirim', 'delivered' => 'sampai', 'read' => 'dibaca', 'failed' => 'gagal'][$message->status] ?? $message->status }}@endif</div>
                    @if($message->status === 'failed' && $message->error)<div style="color:#b42318;font-size:.78em">{{ $message->error }}</div>@endif
                </div>
            @endforeach
        </div>
        @if($sendMode === 'template')
            <form method="post" action="{{ route('inbox.template', $selected->id) }}" class="form-stack" style="margin-top:10px">@csrf
                <p class="muted">Pelanggan terakhir menulis lebih dari 24 jam lalu, jadi hanya template yang sudah disetujui Meta yang boleh dikirim. Setiap pesan template dikenai biaya Meta.</p>
                <div style="display:flex;gap:8px;flex-wrap:wrap"><label>Nama template<input name="template_name" value="{{ old('template_name') }}" placeholder="pengingat_pesanan" required></label>
                <label>Bahasa<input name="language" value="{{ old('language', 'id') }}" size="6" required></label></div>
                <label>Isi variabel <span class="optional">satu baris per variabel, urut &#123;&#123;1&#125;&#125;, &#123;&#123;2&#125;&#125;, dst</span><textarea name="parameters" rows="3">{{ old('parameters') }}</textarea></label>
                <button class="btn btn-primary" @disabled(! $ready)>Kirim template</button>
            </form>
        @elseif($sendMode === 'closed')
            <p class="muted" style="margin-top:10px">Jendela balas 7 hari sudah tutup. Chat bisa dibalas lagi setelah pelanggan menulis.</p>
        @else
            <form method="post" action="{{ route('inbox.send', $selected->id) }}" class="form-stack" style="margin-top:10px">@csrf
                <textarea id="reply-body" name="body" rows="3" maxlength="4000" placeholder="{{ $isComment ? 'Tulis balasan publik di bawah komentar…' : 'Tulis balasan…' }}" required>{{ old('body') }}</textarea>
                <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                    <button class="btn btn-primary" @disabled(! $ready)>{{ $isComment ? 'Balas komentar' : 'Kirim' }}</button>
                    @if($aiReady)<button type="submit" class="btn btn-secondary" formaction="{{ route('inbox.suggest', $selected->id) }}" formnovalidate>Saran balasan AI</button>@endif
                    @if($catalogUrl)<button type="button" class="btn btn-secondary" data-insert="Katalog kami: {{ $catalogUrl }}">Sisipkan link katalog</button>@endif
                    @foreach($snippets as $title => $text)<button type="button" class="btn btn-secondary" data-insert="{{ $text }}">{{ $title }}</button>@endforeach
                    @foreach($quickReplies as $reply)<button type="button" class="btn btn-secondary" data-insert="{{ str_replace(['{nama}', '{toko}'], [$customerName ?? ($selected->contact_name ?: 'Kak'), $currentTenant->name ?? ''], $reply->body) }}">{{ $reply->title }}</button>@endforeach
                </div>
                <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                    <input type="search" id="product-search" placeholder="Cari produk untuk sisipkan harga" autocomplete="off" style="max-width:260px"><span id="product-results" style="display:flex;gap:6px;flex-wrap:wrap"></span>
                    @if(in_array($currentRole->key ?? '', ['owner', 'manager'], true))<a class="btn btn-secondary" href="{{ route('quotations.create') }}">Buat penawaran</a>@endif
                    <a class="btn btn-secondary" href="{{ route('pos.index') }}">Buka kasir</a>
                </div>
            </form>
            @if($selected->channel === 'whatsapp' && $sendMode === 'free')
                <form method="post" action="{{ route('inbox.file', $selected->id) }}" enctype="multipart/form-data" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin-top:8px">@csrf
                    <input type="file" name="file" accept=".jpg,.jpeg,.png,.pdf,.doc,.docx,.xls,.xlsx" required><input name="caption" maxlength="1000" placeholder="Keterangan (opsional)"><button class="btn btn-secondary" @disabled(! $ready)>Kirim gambar/berkas</button>
                </form>
            @endif
            @if($isComment && $canPrivateReply)
                <form method="post" action="{{ route('inbox.private-reply', $selected->id) }}" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin-top:8px">@csrf
                    <input name="body" maxlength="1000" placeholder="Pesan pribadi ke pemilik komentar (sekali saja)" style="flex:1;min-width:200px" required><button class="btn btn-secondary" @disabled(! $ready)>Balas lewat DM</button>
                </form>
            @endif
        @endif
    @else
        <div class="empty-state"><b>Pilih chat di sebelah kiri</b><span>Balas langsung dari sini; pelanggan baru otomatis dibuatkan kontak.</span></div>
    @endif
    </div>

    <div class="card section-card">
    @if($selected)
        <div class="section-title"><h2>Profil pelanggan</h2></div>
        @if($profile)
            <p><b>{{ $profile['customer']->name }}</b><br><span class="muted">{{ $profile['customer']->phone }}</span></p>
            @if($profile['customer']->notes)<p class="muted">{{ $profile['customer']->notes }}</p>@endif
            <p>Piutang berjalan: <b>{{ $rp($profile['outstanding']) }}</b></p>
            @if($profile['installments']->isNotEmpty())<p>Cicilan: @foreach($profile['installments'] as $contract)<a href="{{ route('installments.show', $contract->id) }}">{{ $contract->contract_number }}</a>@unless($loop->last), @endunless @endforeach</p>@endif
            <div class="muted" style="margin-top:8px">Pembelian terakhir</div>
            @forelse($profile['sales'] as $sale)<div style="font-size:.88em"><a href="{{ route('sales.show', $sale->id) }}">{{ $sale->sale_number }}</a> · {{ $rp($sale->grand_total) }}<br><span class="muted">{{ \Illuminate\Support\Carbon::parse($sale->sold_at)->format('d M Y') }}</span></div>@empty<div class="muted">Belum ada pembelian.</div>@endforelse
        @else
            <p class="muted">Kontak belum terhubung ke data pelanggan.</p>
        @endif
    @else
        <p class="muted">Riwayat beli, piutang, dan cicilan pelanggan tampil di sini saat chat dibuka.</p>
    @endif
    </div>
</div>
<script>
document.querySelectorAll('[data-insert]').forEach(function (button) {
    button.addEventListener('click', function () {
        var field = document.getElementById('reply-body');
        field.value = (field.value ? field.value + '\n' : '') + button.dataset.insert;
        field.focus();
    });
});
var search = document.getElementById('product-search');
if (search) {
    var timer = null;
    search.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(function () {
            var results = document.getElementById('product-results');
            results.textContent = '';
            if (search.value.trim().length < 2) { return; }
            fetch(@json(route('inbox.products')) + '?q=' + encodeURIComponent(search.value.trim()), { headers: { Accept: 'application/json' } })
                .then(function (response) { return response.json(); })
                .then(function (items) {
                    items.forEach(function (item) {
                        var button = document.createElement('button');
                        button.type = 'button'; button.className = 'btn btn-secondary'; button.textContent = item.name;
                        button.addEventListener('click', function () { var field = document.getElementById('reply-body'); field.value = (field.value ? field.value + '\n' : '') + item.text; field.focus(); });
                        results.appendChild(button);
                    });
                    if (!items.length) { results.textContent = 'Tidak ada produk katalog yang cocok.'; }
                }).catch(function () {});
        }, 300);
    });
}
var thread = document.getElementById('thread');
if (thread) { thread.scrollTop = thread.scrollHeight; }
(function () {
    var current = @json($selected ? ($selected->last_message_at) : null);
    setInterval(function () {
        var field = document.getElementById('reply-body');
        if (document.hidden || (field && field.value)) { return; }
        fetch(@json(route('inbox.poll')) + @json($selected ? '?c='.$selected->id : ''), { headers: { Accept: 'application/json' } })
            .then(function (response) { return response.json(); })
            .then(function (data) { if (data.latest && data.latest !== current) { location.reload(); } })
            .catch(function () {});
    }, 20000);
})();
</script>
@endsection
