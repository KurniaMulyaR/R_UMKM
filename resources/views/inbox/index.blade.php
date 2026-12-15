@extends('layouts.app')
@section('title','Kotak masuk')
@section('crumb','Kotak masuk')
@section('content')
@php
    $rp = fn ($n) => 'Rp '.number_format((float) $n, 0, ',', '.');
    $query = fn (array $extra = []) => array_filter(array_merge(['status' => $status, 'label' => $label, 'mine' => $mine ? 1 : null], $extra), fn ($value) => $value !== null && $value !== '');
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
        <div class="section-title" style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap"><h2>{{ $customerName ?? ($selected->contact_name ?: '+'.$selected->contact_id) }} <span class="muted" style="font-size:.7em">+{{ $selected->contact_id }}</span></h2>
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
                @if($windowOpen)Jendela balas bebas sampai {{ \Illuminate\Support\Carbon::parse($selected->last_inbound_at)->addHours(24)->timezone($currentTenant->timezone ?? 'Asia/Jakarta')->format('d M H:i') }}
                @else Jendela 24 jam sudah tutup: pakai template @endif
            </span>
        </div>
        <div id="thread" style="max-height:420px;overflow-y:auto;display:flex;flex-direction:column;gap:6px;padding:8px;background:rgba(0,0,0,.03);border-radius:8px">
            @foreach($messages as $message)
                <div style="max-width:78%;padding:8px 10px;border-radius:10px;white-space:pre-wrap;word-break:break-word;{{ $message->direction === 'in' ? 'align-self:flex-start;background:#fff' : 'align-self:flex-end;background:#dcf8c6' }}">{{ $message->body }}
                    <div class="muted" style="font-size:.72em;text-align:right">{{ \Illuminate\Support\Carbon::parse($message->created_at)->timezone($currentTenant->timezone ?? 'Asia/Jakarta')->format('d M H:i') }}@if($message->direction === 'out') · {{ $message->is_auto ? 'otomatis · ' : '' }}{{ ['sent' => 'terkirim', 'delivered' => 'sampai', 'read' => 'dibaca', 'failed' => 'gagal'][$message->status] ?? $message->status }}@endif</div>
                    @if($message->status === 'failed' && $message->error)<div style="color:#b42318;font-size:.78em">{{ $message->error }}</div>@endif
                </div>
            @endforeach
        </div>
        @if($windowOpen)
            <form method="post" action="{{ route('inbox.send', $selected->id) }}" class="form-stack" style="margin-top:10px">@csrf
                <textarea id="reply-body" name="body" rows="3" maxlength="4000" placeholder="Tulis balasan…" required>{{ old('body') }}</textarea>
                <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                    <button class="btn btn-primary" @disabled(! $ready)>Kirim</button>
                    @if($catalogUrl)<button type="button" class="btn btn-secondary" data-insert="Katalog kami: {{ $catalogUrl }}">Sisipkan link katalog</button>@endif
                    @foreach($quickReplies as $reply)<button type="button" class="btn btn-secondary" data-insert="{{ str_replace(['{nama}', '{toko}'], [$customerName ?? ($selected->contact_name ?: 'Kak'), $currentTenant->name ?? ''], $reply->body) }}">{{ $reply->title }}</button>@endforeach
                </div>
            </form>
        @else
            <form method="post" action="{{ route('inbox.template', $selected->id) }}" class="form-stack" style="margin-top:10px">@csrf
                <p class="muted">Pelanggan terakhir menulis lebih dari 24 jam lalu, jadi hanya template yang sudah disetujui Meta yang boleh dikirim. Setiap pesan template dikenai biaya Meta.</p>
                <div style="display:flex;gap:8px;flex-wrap:wrap"><label>Nama template<input name="template_name" value="{{ old('template_name') }}" placeholder="pengingat_pesanan" required></label>
                <label>Bahasa<input name="language" value="{{ old('language', 'id') }}" size="6" required></label></div>
                <label>Isi variabel <span class="optional">satu baris per variabel, urut {{ '{{1}}' }}, {{ '{{2}}' }}, dst</span><textarea name="parameters" rows="3">{{ old('parameters') }}</textarea></label>
                <button class="btn btn-primary" @disabled(! $ready)>Kirim template</button>
            </form>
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
