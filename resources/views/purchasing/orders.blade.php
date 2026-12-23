@extends('layouts.app')
@section('title','Pesanan beli')
@section('crumb','Pesanan beli')
@section('content')
@php $labels = ['draft'=>'Draf','ordered'=>'Dipesan','partially_received'=>'Sebagian diterima','received'=>'Selesai','cancelled'=>'Dibatalkan']; @endphp
<div class="page-heading"><div><div class="eyebrow">PEMBELIAN</div><h1>Pesanan beli</h1><p>Pesan barang ke supplier, terima stok, dan pantau hutang.</p></div><div style="display:flex;gap:8px">@if(in_array($currentRole->key ?? '', ['owner', 'manager'], true))<a class="btn btn-secondary" href="{{ route('purchasing.restock') }}">Rekomendasi restock</a>@endif<a class="btn btn-primary" href="{{ route('purchasing.create') }}">＋ Pesanan baru</a></div></div>
@if(in_array($currentRole->key ?? '', ['owner', 'manager'], true))
<details class="card section-card" style="margin-bottom:14px" @if($errors->has('scan')) open @endif><summary><b>Baca nota pembelian (AI)</b> <small class="muted">foto atau teks nota pemasok → draf pesanan</small></summary>
    <form method="post" action="{{ route('purchasing.scan') }}" enctype="multipart/form-data" class="form-grid" style="margin-top:12px">@csrf
        <label>Foto nota<input type="file" name="photo" accept="image/jpeg,image/png,image/webp"></label>
        <label>Atau tempel teks nota<textarea name="text" rows="3" maxlength="4000"></textarea></label>
        <div><button class="btn btn-primary">Baca nota</button> <small class="muted">Foto tidak disimpan. Hasilnya diperiksa dulu sebelum jadi draf PO.</small></div>
    </form>
</details>
@endif
<div class="feature-summary" style="grid-template-columns:repeat(2,minmax(0,1fr))">
    <div class="card feature-stat"><span class="feature-stat-icon partial-icon">Rp</span><div><small>Hutang supplier berjalan</small><b>Rp {{ number_format($payable,0,',','.') }}</b></div></div>
    <div class="card feature-stat"><span class="feature-stat-icon ready-icon">▤</span><div><small>Total pesanan</small><b>{{ $orders->total() }}</b></div></div>
</div>
<div class="card section-card">
    <div class="table-wrap"><table>
        <thead><tr><th>NOMOR PO</th><th>SUPPLIER</th><th>DIBUAT</th><th>STATUS</th><th class="text-right">TOTAL</th><th class="text-right">AKSI</th></tr></thead>
        <tbody>
        @forelse($orders as $order)
            <tr><td><a class="td-main" href="{{ route('purchasing.show',$order->id) }}">{{ $order->po_number }}</a></td><td>{{ $order->supplier_name }}</td><td>{{ \Illuminate\Support\Carbon::parse($order->created_at)->format('d M Y') }}</td><td><span class="status {{ in_array($order->status,['draft','ordered','partially_received']) ? 'pending' : ($order->status === 'cancelled' ? 'voided' : '') }}">{{ $labels[$order->status] ?? $order->status }}</span></td><td class="money text-right">Rp {{ number_format($order->total,0,',','.') }}</td><td><div class="purchase-order-actions">@if($order->status === 'received')<button type="button" class="btn btn-secondary" data-completed-order-detail data-url="{{ route('purchasing.show', ['id' => $order->id, 'modal' => 1]) }}" data-title="{{ $order->po_number }}" aria-label="Detail {{ $order->po_number }}">Detail</button>@else<a class="btn btn-secondary" href="{{ route('purchasing.show',$order->id) }}" aria-label="Detail {{ $order->po_number }}">Detail</a>@endif<a class="btn btn-primary" href="{{ route('purchasing.create',['repeat_from' => $order->id]) }}" aria-label="Pembelian ulang dari {{ $order->po_number }}"><span aria-hidden="true">↻</span> Beli ulang</a></div></td></tr>
        @empty
            <tr><td colspan="6"><div class="empty-state"><div class="empty-icon">▤</div><b>Belum ada pesanan beli</b><span>Buat pesanan pertama setelah menambahkan supplier.</span><a class="btn btn-secondary" href="{{ route('purchasing.suppliers') }}">Kelola supplier</a></div></td></tr>
        @endforelse
        </tbody>
    </table></div>
    <div class="pagination">{{ $orders->links() }}</div>
</div>
<dialog id="completed-order-dialog" class="completed-order-dialog">
    <div class="completed-order-heading"><div><span class="eyebrow">DETAIL PESANAN SELESAI</span><h2 id="completed-order-title">Detail pesanan</h2></div><button type="button" class="btn btn-secondary" data-close-completed-order aria-label="Tutup">×</button></div>
    <div id="completed-order-content" class="completed-order-content"><p class="muted">Memuat detail pesanan…</p></div>
</dialog>
<style>.purchase-order-actions{display:flex;justify-content:flex-end;gap:6px;white-space:nowrap}.purchase-order-actions .btn{min-height:34px;padding:7px 10px;font-size:11px}@media(max-width:700px){.purchase-order-actions{flex-direction:column;align-items:stretch}.purchase-order-actions .btn{justify-content:center}}</style>
<style>
.completed-order-dialog{width:min(900px,calc(100vw - 28px));max-width:none;max-height:85vh;padding:22px;border:1px solid var(--line);border-radius:18px;background:var(--surface);color:var(--ink);box-shadow:0 24px 80px #10254a38}
.completed-order-dialog::backdrop{background:#10254a80;backdrop-filter:blur(3px)}
.completed-order-heading{display:flex;align-items:center;justify-content:space-between;gap:14px;margin-bottom:18px}.completed-order-heading h2{margin:4px 0 0;font-size:20px}.completed-order-content{overflow:auto;max-height:65vh}.completed-order-summary{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:18px}.completed-order-summary>div{display:grid;gap:5px;padding:12px;border:1px solid var(--line);border-radius:12px}.completed-order-summary span{color:var(--muted);font-size:11px}.completed-order-summary b{font-size:13px}.completed-order-items{max-height:45vh;overflow:auto}
@media(max-width:650px){.completed-order-summary{grid-template-columns:repeat(2,minmax(0,1fr))}.completed-order-dialog{padding:16px}}
</style>
@push('scripts')
<script>
(() => {
    const dialog = document.getElementById('completed-order-dialog');
    const title = document.getElementById('completed-order-title');
    const content = document.getElementById('completed-order-content');
    document.querySelectorAll('[data-completed-order-detail]').forEach((button) => button.addEventListener('click', async () => {
        title.textContent = button.dataset.title || 'Detail pesanan';
        content.innerHTML = '<p class="muted">Memuat detail pesanan…</p>';
        dialog.showModal();
        try {
            const response = await fetch(button.dataset.url, { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' } });
            if (!response.ok) throw new Error('Detail pesanan gagal dimuat.');
            content.innerHTML = await response.text();
        } catch (error) {
            content.innerHTML = '<p role="alert">' + (error.message || 'Detail pesanan gagal dimuat.') + '</p>';
        }
    }));
    document.querySelectorAll('[data-close-completed-order]').forEach((button) => button.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
})();
</script>
@endpush
@endsection
