@extends('layouts.app')
@section('title','Pesanan beli baru')
@section('crumb','Pesanan beli')
@section('content')
<div class="page-heading"><div><div class="eyebrow">PEMBELIAN</div><h1>{{ $repeatSource ? 'Pembelian ulang' : 'Pesanan beli baru' }}</h1><p>{{ $repeatSource ? 'Periksa kembali supplier, jumlah, dan harga sebelum menyimpan draf baru.' : 'Pilih supplier dan barang yang akan dipesan.' }}</p></div></div>
@if($suppliers->isEmpty())
    <div class="card empty-state"><div class="empty-icon">▤</div><b>Belum ada supplier</b><span>Tambahkan supplier terlebih dahulu.</span><a class="btn btn-primary" href="{{ route('purchasing.suppliers') }}">Kelola supplier</a></div>
@else
<form method="post" action="{{ route('purchasing.store') }}" class="card form-card">@csrf
    <div class="form-grid">
        <label>Supplier<select name="supplier_id" required>@foreach($suppliers as $supplier)<option value="{{ $supplier->id }}" @selected(old('supplier_id', $repeatSource->supplier_id ?? null) === $supplier->id)>{{ $supplier->name }}</option>@endforeach</select></label>
        <label>Dibutuhkan pada <span class="optional">opsional</span><input type="date" name="needed_at" value="{{ old('needed_at') }}"></label>
    </div>
    <div class="divider"></div>
    @if($repeatSource)<div class="notice" style="margin-bottom:16px">Draf ini disalin dari {{ $repeatSource->po_number }}. Pesanan lama tidak diubah.</div>@endif
    <div class="section-title"><h2>Barang</h2><button type="button" class="small-link" id="add-line">＋ Tambah baris</button></div>
    <div class="po-line-head" aria-hidden="true"><span>Barang</span><span>Jumlah</span><span>Harga beli per unit (Rp)</span><span></span></div>
    <div id="po-lines" class="form-stack"></div>
    <div class="total-row grand" style="margin-top:16px"><span>Total pesanan</span><b id="po-total">Rp 0</b></div>
    <div class="form-actions"><a class="btn btn-secondary" href="{{ route('purchasing.index') }}">Batal</a><button class="btn btn-primary">{{ $repeatSource ? 'Simpan draf pembelian ulang' : 'Simpan sebagai draf' }}</button></div>
</form>
@endif
@endsection
@push('scripts')
<style>
.po-line-head{display:grid;grid-template-columns:2fr 1fr 1fr 40px;gap:10px;padding:0 4px 8px;color:var(--muted,#718096);font-size:12px;font-weight:700}
@media(max-width:700px){.po-line-head{grid-template-columns:1.4fr 1fr 1fr 36px;font-size:10px;gap:6px}}
</style>
<script>
(function () {
    const variants = @json($variantOptions);
    const initialItems = @json($initialItems);
    const host = document.getElementById('po-lines');
    if (!host) return;
    let index = 0;
    const fmt = (n) => 'Rp ' + new Intl.NumberFormat('id-ID').format(Math.round(n));
    function recalc() {
        let total = 0;
        host.querySelectorAll('.payment-row').forEach((row) => {
            total += (parseFloat(row.querySelector('.q').value) || 0) * (parseFloat(row.querySelector('.c').value) || 0);
        });
        document.getElementById('po-total').textContent = fmt(total);
    }
    function addLine(item = null) {
        const i = index++;
        const selectedVariantId = item?.variant_id || variants[0]?.id;
        const selectedVariant = variants.find((variant) => variant.id === selectedVariantId);
        const precision = Number(item?.precision ?? selectedVariant?.precision ?? 0);
        const quantityStep = precision === 0 ? '1' : (1 / (10 ** precision)).toFixed(precision);
        const row = document.createElement('div');
        row.className = 'payment-row';
        row.style.gridTemplateColumns = '2fr 1fr 1fr auto';
        row.innerHTML = '<select name="items[' + i + '][variant_id]" required>' + variants.map((v) => '<option value="' + v.id + '" data-cost="' + v.cost + '" ' + (v.id === selectedVariantId ? 'selected' : '') + '>' + v.label.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;') + '</option>').join('') + '</select>'
            + '<input class="q" type="number" name="items[' + i + '][quantity]" min="' + quantityStep + '" step="' + quantityStep + '" value="' + (item?.quantity ?? 1) + '" required aria-label="Jumlah">'
            + '<input class="c" type="number" name="items[' + i + '][unit_cost]" min="0" step="1" required aria-label="Harga beli">'
            + '<button type="button" aria-label="Hapus baris">×</button>';
        const select = row.querySelector('select');
        const cost = row.querySelector('.c');
        const quantity = row.querySelector('.q');
        cost.value = item?.unit_cost ?? (variants.find((variant) => variant.id === selectedVariantId)?.cost ?? 0);
        select.addEventListener('change', () => {
            const selected = variants.find((variant) => variant.id === select.value);
            const selectedPrecision = Number(selected?.precision ?? 0);
            const selectedStep = selectedPrecision === 0 ? '1' : (1 / (10 ** selectedPrecision)).toFixed(selectedPrecision);
            const currentQuantity = Number(quantity.value) || 0;
            quantity.step = selectedStep;
            quantity.min = selectedStep;
            quantity.value = selectedPrecision === 0 ? String(Math.round(currentQuantity)) : String(Number(currentQuantity.toFixed(selectedPrecision)));
            cost.value = select.selectedOptions[0].dataset.cost;
            recalc();
        });
        row.addEventListener('input', recalc);
        row.querySelector('button').addEventListener('click', () => { if (host.children.length > 1) { row.remove(); recalc(); } });
        host.appendChild(row);
        recalc();
    }
    document.getElementById('add-line').addEventListener('click', addLine);
    if (initialItems.length) initialItems.forEach((item) => addLine(item));
    else addLine();
})();
</script>
@endpush
