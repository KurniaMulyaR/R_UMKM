@extends('layouts.app')
@section('title',$order->po_number)
@section('crumb','Pesanan beli')
@section('content')
@php
    $labels = ['draft'=>'Draf','ordered'=>'Dipesan','partially_received'=>'Sebagian diterima','received'=>'Selesai','cancelled'=>'Dibatalkan'];
    $canManage = in_array($currentRole->key ?? '', ['owner','manager'], true);
    $canReceive = in_array($order->status, ['ordered','partially_received'], true);
    $qty = fn ($n) => rtrim(rtrim(number_format((float) $n, 4, ',', '.'), '0'), ',');
@endphp
<div class="page-heading">
    <div><div class="eyebrow">PESANAN BELI</div><h1>{{ $order->po_number }}</h1><p>{{ $order->supplier_name }} · dibuat {{ \Illuminate\Support\Carbon::parse($order->created_at)->format('d M Y') }}@if($order->supplier_invoice_number) · nota pemasok {{ $order->supplier_invoice_number }}@endif @if(($order->source ?? '') === 'scan') · dari foto nota @endif</p></div>
    <div style="display:flex;gap:10px;align-items:center"><a class="btn btn-secondary" href="{{ route('purchasing.index') }}">← Kembali ke pesanan</a><span class="status {{ in_array($order->status,['draft','ordered','partially_received']) ? 'pending' : ($order->status === 'cancelled' ? 'voided' : '') }}">{{ $labels[$order->status] ?? $order->status }}</span>
    @if($canManage && in_array($order->status, ['ordered','partially_received'], true))<form method="post" action="{{ route('purchasing.whatsapp',$order->id) }}">@csrf<button class="btn btn-secondary" title="Membuka WhatsApp dengan pesan siap kirim; Anda menekan kirim sendiri">Kirim ke pemasok via WhatsApp</button></form>@endif
    @if($canManage && $order->status === 'draft')<form method="post" action="{{ route('purchasing.approve',$order->id) }}">@csrf<button class="btn btn-primary">Setujui &amp; pesan</button></form>@endif</div>
</div>

<form method="post" action="{{ route('purchasing.receive',$order->id) }}" class="card section-card">@csrf
    <div class="section-title"><h2>Barang pesanan</h2></div>
    <div class="table-wrap"><table>
        <thead><tr><th>BARANG</th><th>DIPESAN</th><th>DITERIMA</th><th>HARGA BELI</th><th class="text-right">JUMLAH</th>@if($canReceive)<th>TERIMA SEKARANG</th>@endif</tr></thead>
        <tbody>
        @foreach($items as $item)
            @php $remaining = (float) $item->ordered_quantity - (float) $item->received_quantity; @endphp
            <tr><td class="td-main">{{ $item->name_snapshot }}@if(($item->line_type ?? 'stock') === 'asset') <span class="status">Aset</span>@endif<span class="td-sub">{{ $item->sku_snapshot }}</span></td><td>{{ $qty($item->ordered_quantity) }}</td><td>{{ $qty($item->received_quantity) }}</td><td>Rp {{ number_format($item->unit_cost,0,',','.') }}</td><td class="money text-right">Rp {{ number_format($item->line_total,0,',','.') }}</td>
            @if($canReceive)
                <td>
                    @if($remaining > 0)
                        <input type="number" name="quantities[{{ $item->id }}]" min="0" max="{{ $remaining }}" step="{{ ($item->line_type ?? 'stock') === 'asset' ? '1' : '0.0001' }}" value="{{ $remaining }}" style="max-width:130px">
                        @if(in_array($item->product_variant_id, $batchTracked, true))
                            <div class="receipt-batch-fields" style="margin-top:8px">
                                <label>No. batch <span class="optional">opsional</span><input name="batches[{{ $item->id }}][number]" maxlength="64" placeholder="Mis. LOT-001"></label>
                                <label>Tanggal kedaluwarsa <span class="optional">wajib · lihat tanggal di kemasan</span><input type="date" name="batches[{{ $item->id }}][expires_on]" data-batch-expiry></label>
                            </div>
                        @endif
                    @else
                        <span class="muted">Lengkap</span>
                    @endif
                </td>
            @endif
            </tr>
        @endforeach
        </tbody>
    </table></div>
    <div class="divider"></div>
    <div class="detail-row"><span>Total pesanan</span><b>Rp {{ number_format($order->total,0,',','.') }}</b></div>
    @if($canReceive)
        <div class="form-grid" style="margin-top:14px"><label>Nomor faktur supplier <span class="optional">opsional</span><input name="supplier_invoice_number" maxlength="128"></label></div>
        <div class="form-actions"><button class="btn btn-primary">Terima barang</button></div>
    @endif
</form>

<div class="card section-card">
    @php
        $unpaidBills = $bills->whereIn('status', ['open', 'partial'])->where('balance_due', '>', 0);
        $unpaidTotal = (float) $unpaidBills->sum('balance_due');
    @endphp
    <div class="section-title"><h2>Tagihan supplier</h2></div>
    @if($canManage && $unpaidBills->isNotEmpty())
        <form method="post" enctype="multipart/form-data" data-supplier-payment-form action="{{ route('purchasing.pay-all', $order->id) }}" class="form-grid" style="align-items:end;margin:0 0 18px;padding:16px;border:1px solid var(--line);border-radius:14px;background:var(--primary-soft)">
            @csrf
            <label>Metode pembayaran semua tagihan
                <select name="method"><option value="cash">Tunai</option><option value="bank_transfer">Transfer bank</option></select>
            </label>
            <label data-payment-proof-field hidden>Bukti transfer <span class="optional">wajib untuk transfer · JPG, PNG, PDF · maks. 5 MB</span><input type="file" name="payment_proof" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"></label>
            <div><span class="td-sub" style="margin:0 0 5px">{{ $unpaidBills->count() }} tagihan · total pembayaran</span><b style="display:block">Rp {{ number_format($unpaidTotal,0,',','.') }}</b></div>
            <button class="btn btn-primary">Bayar semua tagihan</button>
        </form>
    @endif
    @forelse($bills as $bill)
        <div class="detail-row" style="align-items:center;flex-wrap:wrap">
            <span><b>{{ $bill->bill_number }}</b><span class="td-sub">Jatuh tempo {{ \Illuminate\Support\Carbon::parse($bill->due_at)->format('d M Y') }}{{ $bill->supplier_invoice_number ? ' · Faktur '.$bill->supplier_invoice_number : '' }}</span></span>
            <span style="text-align:right"><b>Rp {{ number_format($bill->total,0,',','.') }}</b><span class="td-sub">Sisa Rp {{ number_format($bill->balance_due,0,',','.') }} · <span class="status {{ $bill->status === 'paid' ? '' : 'pending' }}">{{ ['open'=>'Belum dibayar','partial'=>'Dicicil','paid'=>'Lunas'][$bill->status] ?? $bill->status }}</span></span></span>
        </div>
        @foreach($billPayments->get($bill->id, collect()) as $billPayment)
            @php $paymentMetadata = json_decode($billPayment->metadata ?? '', true) ?: []; @endphp
            @if($billPayment->method === 'bank_transfer' && !empty($paymentMetadata['proof_path']))
                <p style="margin:0 0 6px"><a class="small-link" href="{{ route('purchasing.bill-payment-proof', [$bill->id, $billPayment->id]) }}">Lihat bukti transfer · Rp {{ number_format($billPayment->amount,0,',','.') }} ↗</a></p>
            @endif
        @endforeach
        @if($canManage)<p style="margin:0 0 6px"><a class="small-link" href="{{ route('purchasing.return.create',$bill->id) }}">Retur barang / riwayat retur →</a></p>@endif
        @if($canManage && in_array($bill->status,['open','partial'],true))
            <details style="margin:6px 0 16px">
                <summary class="small-link" style="cursor:pointer">Bayar sebagian tagihan ini</summary>
                <form method="post" enctype="multipart/form-data" data-supplier-payment-form action="{{ route('purchasing.pay',$bill->id) }}" class="form-grid" style="align-items:end;margin:8px 0 0">@csrf
                <label>Metode<select name="method"><option value="cash">Tunai</option><option value="bank_transfer">Transfer bank</option></select></label>
                <label>Nominal<input type="number" name="amount" min="1" max="{{ $bill->balance_due }}" step="1" value="{{ (int) $bill->balance_due }}" required></label>
                <label data-payment-proof-field hidden>Bukti transfer <span class="optional">wajib untuk transfer · JPG, PNG, PDF · maks. 5 MB</span><input type="file" name="payment_proof" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"></label>
                <button class="btn btn-primary">Bayar supplier</button>
                </form>
            </details>
        @endif
    @empty
        <span class="muted">Tagihan dibuat otomatis setiap barang diterima.</span>
    @endforelse
</div>

@if($canManage && in_array($order->status,['draft','ordered'],true))
<details class="card section-card"><summary class="small-link">Batalkan pesanan</summary>
    <form method="post" action="{{ route('purchasing.cancel',$order->id) }}" class="form-stack" style="margin-top:14px">@csrf
        <label>Alasan pembatalan<input name="reason" required minlength="3" maxlength="500"></label>
        <button class="btn btn-danger">Batalkan pesanan</button>
    </form>
</details>
@endif
<style>.receipt-batch-fields{display:grid;grid-template-columns:repeat(2,minmax(125px,1fr));gap:6px;max-width:390px}.receipt-batch-fields label{display:grid;gap:3px;color:var(--muted);font-size:10px}.receipt-batch-fields input{width:100%;min-width:0;padding:7px;border:1px solid var(--line);border-radius:8px;background:var(--surface);color:var(--ink);font-size:11px}[data-payment-proof-field][hidden]{display:none!important}@media(max-width:620px){.receipt-batch-fields{grid-template-columns:1fr}}</style>
@push('scripts')
<script>
    document.querySelectorAll('[data-supplier-payment-form]').forEach((form) => {
        const method = form.querySelector('[name="method"]');
        const proof = form.querySelector('[name="payment_proof"]');
        const proofField = form.querySelector('[data-payment-proof-field]');
        const syncProofRequirement = () => {
            const isTransfer = method.value === 'bank_transfer';
            proof.required = isTransfer;
            proofField.hidden = !isTransfer;
            if (!isTransfer) proof.value = '';
        };
        method.addEventListener('change', syncProofRequirement);
        syncProofRequirement();
    });
    document.querySelectorAll('input[name^="quantities["]').forEach((quantity) => {
        const expiry = quantity.closest('tr')?.querySelector('[data-batch-expiry]');
        if (!expiry) return;
        const syncExpiryRequirement = () => { expiry.required = Number(quantity.value) > 0; };
        quantity.addEventListener('input', syncExpiryRequirement);
        syncExpiryRequirement();
    });
</script>
@endpush
@endsection
