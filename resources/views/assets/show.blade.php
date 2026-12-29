@extends('layouts.app')
@section('title',$asset->name)
@section('crumb','Aset usaha')
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.'); @endphp
<div class="page-heading"><div><div class="eyebrow">{{ $asset->code }}</div><h1>{{ $asset->name }}</h1><p>{{ $categories[$asset->category] ?? $asset->category }}{{ $asset->location ? ' · '.$asset->location : '' }}{{ $asset->serial_number ? ' · SN '.$asset->serial_number : '' }}</p></div><span class="status {{ in_array($asset->status, ['disposed','inactive','deleted'], true) ? 'voided' : '' }}">{{ ['active' => 'Aktif', 'inactive' => 'Nonaktif', 'disposed' => 'Dilepas', 'deleted' => 'Dihapus'][$asset->status] ?? $asset->status }}</span></div>
<div class="detail-grid">
    <div class="card section-card"><div class="section-title"><h2>Nilai &amp; umur</h2></div><div class="detail-list">
        <div class="detail-row"><span>Penanggung jawab</span><b>{{ $responsible ?? 'Belum ditentukan' }}</b></div>
        <div class="detail-row"><span>Tanggal beli</span><b>{{ \Illuminate\Support\Carbon::parse($asset->purchase_date)->format('d M Y') }}</b></div>
        <div class="detail-row"><span>Umur</span><b>{{ $asset->age_label }} dari {{ $asset->useful_life_months }} bulan</b></div>
        <div class="detail-row"><span>Harga beli</span><b>{{ $rp($asset->purchase_cost) }}</b></div>
        <div class="detail-row"><span>Penyusutan terkumpul</span><b>{{ $rp($asset->accumulated) }}</b></div>
        <div class="detail-row"><span>Nilai buku</span><b>{{ $rp($asset->book_value) }}</b></div>
        <div class="detail-row"><span>Total biaya perawatan</span><b>{{ $rp($maintenanceCost) }}</b></div>
        @if($asset->next_maintenance_due)<div class="detail-row"><span>Perawatan berikutnya</span><b>{{ \Illuminate\Support\Carbon::parse($asset->next_maintenance_due)->format('d M Y') }}</b></div>@endif
        @if($asset->status === 'disposed')<div class="detail-row"><span>Dilepas</span><b>{{ \Illuminate\Support\Carbon::parse($asset->disposed_at)->format('d M Y') }} · {{ $asset->disposal_reason }}</b></div>@endif
        @if($asset->status === 'disposed' && $asset->disposal_type)<div class="detail-row"><span>Jenis pelepasan</span><b>{{ ['sold' => 'Dijual', 'broken' => 'Rusak', 'lost' => 'Hilang', 'donated' => 'Dihibahkan'][$asset->disposal_type] ?? $asset->disposal_type }}@if($asset->disposal_proceeds > 0) · hasil {{ $rp($asset->disposal_proceeds) }}@endif</b></div>@endif
        @if($asset->warranty_until)<div class="detail-row"><span>Garansi pemasok sampai</span><b>{{ \Illuminate\Support\Carbon::parse($asset->warranty_until)->format('d M Y') }}</b></div>@endif
        @if($asset->vehicle_tax_due)<div class="detail-row"><span>Pajak kendaraan</span><b>{{ \Illuminate\Support\Carbon::parse($asset->vehicle_tax_due)->format('d M Y') }}</b></div>@endif
        @if($asset->vehicle_permit_due)<div class="detail-row"><span>STNK / KIR</span><b>{{ \Illuminate\Support\Carbon::parse($asset->vehicle_permit_due)->format('d M Y') }}</b></div>@endif
    </div>
    @if($asset->responsible_employee_id && $asset->next_maintenance_due && ! in_array($asset->status, ['disposed','deleted'], true))<form method="post" action="{{ route('assets.remind-whatsapp', $asset->id) }}" style="margin:8px 0">@csrf<button class="btn btn-secondary">Kirim pengingat servis ke {{ $responsible }} lewat WhatsApp</button></form>@endif
    @foreach($damageReports as $report)<div class="alert">Dilaporkan rusak: {{ $report->description }} ({{ $report->status === 'open' ? 'belum ditangani' : 'sedang diservis' }}). <a href="{{ route('assets.damage.index') }}">Kelola laporan</a></div>@endforeach
    @foreach($asset->reminders as $reminder)<div class="alert">{{ $reminder['label'] }} {{ $reminder['state'] === 'overdue' ? 'sudah lewat' : 'segera' }}: {{ \Illuminate\Support\Carbon::parse($reminder['date'])->format('d M Y') }}</div>@endforeach
    @if($asset->replace_hint)<div class="alert">Total biaya perawatan {{ $rp($maintenanceCost) }} sudah mendekati harga beli. Pertimbangkan mengganti aset ini.</div>@endif
    @if($asset->frequent_repairs)<div class="alert">Aset ini diservis berbiaya 3 kali atau lebih dalam 180 hari terakhir. Tinjau apakah masih layak dipakai.</div>@endif
    <p class="muted" style="margin-top:12px;font-size:12px">Nilai buku dihitung garis lurus. Jurnal penyusutan diposting dari halaman daftar aset.</p></div>
    <div class="card section-card"><div class="section-title"><h2>Foto &amp; lampiran</h2></div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:12px">
        @foreach($attachments->where('kind', 'photo') as $attachment)<a href="{{ route('assets.attachments.show', [$asset->id, $attachment->id]) }}" target="_blank" rel="noopener"><img src="{{ route('assets.attachments.show', [$asset->id, $attachment->id]) }}" alt="Foto {{ $asset->name }}" style="width:120px;height:120px;object-fit:cover;border-radius:8px"></a>@endforeach
        </div>
        @forelse($attachments->where('kind', '!=', 'photo') as $attachment)
        <div class="detail-row"><span>{{ $attachment->kind === 'receipt' ? 'Nota' : 'Dokumen' }}</span><b><a href="{{ route('assets.attachments.show', [$asset->id, $attachment->id]) }}" target="_blank" rel="noopener">{{ $attachment->original_name }}</a></b></div>
        @empty @if($attachments->isEmpty())<p class="muted">Belum ada foto atau lampiran.</p>@endif @endforelse
        @foreach($attachments as $attachment)<form method="post" action="{{ route('assets.attachments.destroy', [$asset->id, $attachment->id]) }}" onsubmit="return confirm('Hapus lampiran ini?')" style="display:inline">@csrf @method('DELETE')<button class="small-link" type="submit">Hapus {{ $attachment->original_name }}</button></form> @endforeach
        <form method="post" action="{{ route('assets.attachments.store', $asset->id) }}" enctype="multipart/form-data" class="form-grid" style="align-items:end;margin-top:12px">@csrf
            <label>Jenis<select name="kind"><option value="photo">Foto aset</option><option value="receipt">Nota pembelian</option><option value="other">Dokumen lain</option></select></label>
            <label>Berkas (JPG, PNG, WebP, PDF; maks 5 MB)<input type="file" name="file" accept="image/*,application/pdf" required></label>
            <button class="btn btn-secondary">Unggah</button>
        </form>
    </div>
    @if($rental)<div class="card section-card"><div class="section-title"><h2>Sewa alat</h2></div><div class="detail-list">
        <div class="detail-row"><span>Unit sewa</span><b>{{ $rental['unit_code'] }}</b></div>
        <div class="detail-row"><span>Status</span><b>{{ $rental['current'] ? 'Disewakan ke '.$rental['current'] : 'Tersedia' }}</b></div>
        <div class="detail-row"><span>Pendapatan sewa ({{ $rental['rentals'] }} sewa selesai)</span><b>{{ $rp($rental['revenue']) }}</b></div>
        <div class="detail-row"><span>Biaya perawatan</span><b>{{ $rp($maintenanceCost) }}</b></div>
        <div class="detail-row"><span>Selisih</span><b>{{ $rp($rental['revenue'] - $maintenanceCost) }}</b></div></div></div>@endif
    @if(! in_array($asset->status, ['disposed','deleted'], true))
    <div class="card section-card"><div class="section-title"><h2>Catat perawatan</h2></div>
        <form method="post" action="{{ route('assets.maintenance.store',$asset->id) }}" class="form-stack">@csrf
            <label>Tanggal<input type="date" name="performed_at" required max="{{ now()->toDateString() }}" value="{{ old('performed_at', now()->toDateString()) }}"></label>
            <label>Pekerjaan<input name="description" required maxlength="500" value="{{ old('description') }}"></label>
            <div class="form-grid"><label>Biaya<input type="number" name="cost" min="0" step="1" value="{{ old('cost', 0) }}"></label><label>Dikerjakan oleh<input name="performed_by" maxlength="160" value="{{ old('performed_by') }}"></label></div>
            <label>Biaya dibayar dari<select name="paid_from"><option value="cash">Kas tunai (masuk pembukuan)</option><option value="bank_transfer">Rekening bank (masuk pembukuan)</option><option value="none">Jangan dijurnal (sudah dicatat di pengeluaran)</option></select></label>
            <button class="btn btn-primary">Simpan perawatan</button>
        </form>
    </div>
    @endif
</div>
    <div class="card section-card" id="maintenance-history"><div class="section-title"><h2>Histori servis / maintenance</h2></div>
    @forelse($records as $record)
        <div class="detail-row"><span><b>{{ $record->description }}</b><span class="td-sub">{{ \Illuminate\Support\Carbon::parse($record->performed_at)->format('d M Y') }}{{ $record->performed_by ? ' · '.$record->performed_by : '' }}</span></span><b>{{ $rp($record->cost) }}</b></div>
    @empty
        <span class="muted">Belum ada riwayat perawatan.</span>
    @endforelse
</div>
@if(! $asset->acquisition_journal_entry_id && $asset->status !== 'deleted')
<div class="card section-card"><div class="section-title"><h2>Jurnal perolehan</h2></div>
    <p class="muted" style="margin-bottom:12px">Aset ini belum masuk jurnal, sehingga belum tampil di neraca.</p>
    <form method="post" action="{{ route('assets.acquisition.store',$asset->id) }}" class="form-grid" style="align-items:end">@csrf
        <label>Dibayar dari<select name="funding"><option value="bank_transfer">Rekening bank</option><option value="cash">Kas tunai</option><option value="owner_equity">Modal pemilik (aset disetor)</option></select></label>
        <button class="btn btn-secondary">Posting jurnal perolehan</button>
    </form>
</div>
@endif
<div class="card section-card"><div class="section-title"><h2>Jurnal penyusutan</h2></div>
    @forelse($depreciations as $row)<div class="detail-row"><span>{{ $row->period }}</span><b>{{ $rp($row->amount) }}</b></div>@empty<span class="muted">Belum ada penyusutan yang diposting.</span>@endforelse
</div>
@if(! in_array($asset->status, ['disposed','deleted'], true))
<details class="card section-card"><summary class="small-link">Lepas aset (dijual, rusak, atau hilang)</summary>
    <form method="post" action="{{ route('assets.dispose',$asset->id) }}" class="form-stack" style="margin-top:14px">@csrf
        <div class="form-grid">
            <label>Jenis pelepasan<select name="type"><option value="sold">Dijual</option><option value="broken">Rusak</option><option value="lost">Hilang</option><option value="donated">Dihibahkan</option></select></label>
            <label>Tanggal pelepasan<input type="date" name="disposed_at" max="{{ now()->toDateString() }}" value="{{ now()->toDateString() }}"></label>
            <label>Hasil penjualan <span class="optional">bila dijual</span><input type="number" name="proceeds" min="0" step="1" value="0"></label>
            <label>Diterima di<select name="proceeds_to"><option value="bank_transfer">Rekening bank</option><option value="cash">Kas tunai</option></select></label>
        </div>
        <p class="muted" style="font-size:12px">Bila aset sudah dijurnal, laba atau rugi pelepasan diposting otomatis. Penyusutan sampai bulan pelepasan harus sudah diposting.</p>
        <label>Alasan<input name="reason" required minlength="3" maxlength="500"></label>
        <button class="btn btn-danger" data-confirm="Tandai aset ini sudah dilepas?">Lepas aset</button>
    </form>
</details>
@endif
@endsection
