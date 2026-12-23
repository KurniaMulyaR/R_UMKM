@extends('layouts.app')
@section('title','Pengeluaran')
@section('crumb','Pengeluaran')
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.'); $maxCategory = max(1, (float) $byCategory->max('total')); @endphp
<div class="page-heading"><div><div class="eyebrow">KEUANGAN</div><h1>Pengeluaran</h1><p>Pantau biaya operasional, pembelian barang, dan uang yang sudah dibayarkan.</p></div>
    <div style="display:flex;gap:10px;align-items:center"><form method="get"><input type="month" name="month" value="{{ $month }}" onchange="this.form.submit()" aria-label="Bulan"></form><button class="btn btn-primary" type="button" onclick="document.querySelector('#expense-form').classList.toggle('open')">＋ Catat pengeluaran</button></div></div>
<div class="feature-summary" style="grid-template-columns:repeat(4,minmax(0,1fr))">
    <div class="card feature-stat"><span class="feature-stat-icon ready-icon">Rp</span><div><small>Omzet {{ $monthLabel }}</small><b>{{ $rp($sales) }}</b></div></div>
    <div class="card feature-stat"><span class="feature-stat-icon planned-icon">Rp</span><div><small>Untung kotor</small><b>{{ $rp($grossProfit) }}</b></div></div>
    <div class="card feature-stat"><span class="feature-stat-icon partial-icon">Rp</span><div><small>Total uang keluar</small><b>{{ $rp($cashOutflowTotal) }}</b><small>Operasional {{ $rp($total) }} · Supplier {{ $rp($supplierPaymentsTotal) }}</small></div></div>
    <div class="card feature-stat"><span class="feature-stat-icon {{ $netProfit >= 0 ? 'ready-icon' : 'partial-icon' }}">=</span><div><small>Untung bersih</small><b>{{ $netProfit < 0 ? '− ' : '' }}{{ $rp(abs($netProfit)) }}</b><small>Untung kotor setelah biaya operasional</small></div></div>
</div>
<div id="expense-form" class="card form-card product-form {{ session('ai_notice') ? 'open' : '' }}">
    <h2>Pengeluaran baru</h2>
    @if(session('ai_notice'))<div class="notice">Draf dari AI, periksa semua isian sebelum menyimpan. @foreach(session('ai_notice')['warnings'] as $warning)<div>• {{ $warning }}</div>@endforeach</div>@endif
    <form method="post" action="{{ route('expenses.draft') }}" enctype="multipart/form-data" class="form-grid" style="margin-bottom:14px">@csrf
        <label style="grid-column:1/-1">Input cepat dengan AI <span class="optional">ketik biasa, mis. "bayar listrik 350rb kemarin transfer", atau foto nota (tidak disimpan)</span><input name="text" maxlength="600" placeholder="bayar listrik 350rb kemarin transfer"></label>
        <label>Foto nota <span class="optional">JPG, PNG, WebP, maks 4 MB</span><input type="file" name="receipt" accept="image/jpeg,image/png,image/webp"></label>
        <div class="form-actions" style="align-self:end"><button class="btn btn-secondary">Isi form otomatis</button></div>
    </form>
    <form method="post" action="{{ route('expenses.store') }}">@csrf
        <div class="form-grid">
            <label>Kategori<select name="category">@foreach($categories as $code => $label)<option value="{{ $code }}" @selected(old('category') === $code)>{{ $label }}</option>@endforeach</select></label>
            <label>Nominal<input type="number" name="amount" required min="1" step="1" value="{{ old('amount') }}"></label>
            <label>Dibayar dari<select name="method"><option value="cash">Kas tunai</option><option value="bank_transfer" @selected(old('method') === 'bank_transfer')>Rekening bank</option></select></label>
            <label>Tanggal<input type="date" name="spent_at" required max="{{ now()->toDateString() }}" value="{{ old('spent_at', now()->toDateString()) }}"></label>
            <label>Dibayarkan ke <span class="optional">opsional</span><input name="payee" maxlength="160" value="{{ old('payee') }}"></label>
            <label>Keterangan <span class="optional">opsional</span><input name="description" maxlength="500" value="{{ old('description') }}"></label>
        </div>
        <div class="form-actions"><button class="btn btn-primary">Simpan pengeluaran</button></div>
    </form>
</div>
<div class="dash-grid" style="grid-template-columns:minmax(0,1fr) minmax(0,1.8fr);align-items:start">
    <div class="card section-card"><div class="section-title"><h2>Per kategori</h2></div>
        @forelse($byCategory as $row)
            <div style="margin-bottom:14px"><div class="detail-row" style="border:0;padding:0 0 6px"><span>{{ $row->name }}</span><b>{{ $rp($row->total) }}</b></div><div style="height:8px;border-radius:99px;background:var(--surface-3)"><div style="height:8px;border-radius:99px;background:var(--primary);width:{{ max(3, round($row->total / $maxCategory * 100)) }}%"></div></div></div>
        @empty
            <span class="muted">Belum ada pengeluaran bulan ini.</span>
        @endforelse
    </div>
    <div class="card section-card"><div class="section-title"><h2>Arus kas keluar</h2><span class="status">{{ $cashOutflows->count() }} catatan</span></div>
        <div class="table-wrap"><table>
            <thead><tr><th>TANGGAL</th><th>JENIS</th><th>KETERANGAN</th><th class="text-right">NOMINAL</th><th></th></tr></thead>
            <tbody>
            @forelse($cashOutflows as $outflow)
                <tr @if($outflow->status === 'voided') style="opacity:.55" @endif>
                    <td>{{ \Illuminate\Support\Carbon::parse($outflow->occurred_at)->format('d M') }}<span class="td-sub">{{ $outflow->reference }}</span></td>
                    <td class="td-main">{{ $outflow->kind }}@if($outflow->status === 'voided')<span class="td-sub">Dibatalkan</span>@endif</td>
                    <td>{{ $outflow->payee }}<span class="td-sub">{{ $outflow->description ?: '—' }}</span></td>
                    <td class="money text-right">{{ $rp($outflow->amount) }}</td>
                    <td>
                        @if($outflow->status === 'posted' && $outflow->kind === 'Operasional')<details><summary class="small-link">Batalkan</summary><form method="post" action="{{ route('expenses.void',$outflow->id) }}" class="form-stack" style="margin-top:8px;min-width:200px">@csrf<input name="reason" required minlength="3" maxlength="500" placeholder="Alasan"><button class="btn btn-danger">Batalkan</button></form></details>
                        @elseif($outflow->order_id)<a class="small-link" href="{{ route('purchasing.show', $outflow->order_id) }}" aria-label="Lihat pembelian">Detail</a>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5"><div class="empty-state"><div class="empty-icon">Rp</div><b>Belum ada uang keluar</b><span>Biaya operasional dan pembayaran supplier akan muncul di sini.</span></div></td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>
</div>
<div class="card section-card">
    <div class="section-title"><div><h2>Pembelian barang &amp; tagihan supplier</h2><span class="td-sub">Pembelian yang barangnya diterima pada {{ $monthLabel }} · Total {{ $rp($purchasesReceivedTotal) }}</span></div><span class="status">{{ $purchaseBills->count() }} tagihan</span></div>
    <div class="table-wrap"><table>
        <thead><tr><th>TANGGAL</th><th>TAGIHAN / PO</th><th>SUPPLIER</th><th class="text-right">TOTAL BARANG</th><th class="text-right">DIBAYAR</th><th class="text-right">SISA</th><th>STATUS</th></tr></thead>
        <tbody>
        @forelse($purchaseBills as $bill)
            <tr>
                <td>{{ \Illuminate\Support\Carbon::parse($bill->billed_at)->format('d M Y') }}</td>
                <td>@if($bill->purchase_order_id)<a class="td-main" href="{{ route('purchasing.show', $bill->purchase_order_id) }}">{{ $bill->bill_number }}</a>@else<span class="td-main">{{ $bill->bill_number }}</span>@endif<span class="td-sub">{{ $bill->po_number ?: '—' }}</span></td>
                <td>{{ $bill->supplier_name }}</td>
                <td class="money text-right">{{ $rp($bill->total) }}</td>
                <td class="text-right">{{ $rp($bill->paid_total) }}</td>
                <td class="text-right">{{ $rp($bill->balance_due) }}</td>
                <td><span class="status {{ $bill->status === 'paid' ? '' : 'pending' }}">{{ ['open' => 'Belum dibayar', 'partial' => 'Dicicil', 'paid' => 'Lunas'][$bill->status] ?? $bill->status }}</span></td>
            </tr>
        @empty
            <tr><td colspan="7"><span class="muted">Belum ada barang diterima atau tagihan supplier pada bulan ini.</span></td></tr>
        @endforelse
        </tbody>
    </table></div>
</div>
@endsection
