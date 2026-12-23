@extends('layouts.app')
@section('title','Periksa nota pembelian')
@section('crumb','Pesanan beli')
@section('content')
<div class="page-heading"><div><div class="eyebrow">NOTA PEMBELIAN</div><h1>Periksa nota</h1><p>Hasil bacaan AI hanya draf. Periksa pemasok, produk, jumlah, dan harga; belum ada yang tersimpan.</p></div><a class="btn btn-secondary" href="{{ route('purchasing.index') }}">← Batal</a></div>
@foreach($scan['warnings'] as $warning)<div class="alert">{{ $warning }}</div>@endforeach
<form method="post" action="{{ route('purchasing.scan.create') }}" class="card section-card">@csrf
    <div class="form-grid">
        <label>Pemasok<select name="supplier_id" required><option value="">Pilih pemasok</option>@foreach($suppliers as $supplier)<option value="{{ $supplier->id }}" @selected(old('supplier_id', $scan['supplier_id']) === $supplier->id)>{{ $supplier->name }}</option>@endforeach</select>@if($scan['supplier_name'] !== '')<small class="muted">Di nota: {{ $scan['supplier_name'] }}</small>@endif</label>
        <label>Nomor nota pemasok<input name="supplier_invoice_number" maxlength="80" value="{{ old('supplier_invoice_number', $scan['invoice_number']) }}"></label>
        <label>Tanggal nota<input type="date" name="supplier_invoice_date" value="{{ old('supplier_invoice_date', $scan['invoice_date']) }}"></label>
    </div>
    <div class="table-wrap"><table>
        <thead><tr><th>PAKAI</th><th>TERTULIS DI NOTA</th><th>PRODUK</th><th class="text-right">JUMLAH</th><th class="text-right">HARGA SATUAN</th></tr></thead>
        <tbody>
        @foreach($scan['lines'] as $i => $line)
            @php $variantId = old("items.$i.variant_id", $line['variant_id']); @endphp
            <tr>
                <td><input type="checkbox" name="items[{{ $i }}][include]" value="1" @checked(old('items') ? old("items.$i.include") : $line['variant_id'] !== null)></td>
                <td>{{ $line['name'] }}@if($line['unit']) <small class="muted">({{ $line['unit'] }})</small>@endif<input type="hidden" name="items[{{ $i }}][name]" value="{{ $line['name'] }}">@if($line['note'])<br><small class="muted">{{ $line['note'] }}</small>@endif</td>
                <td><select name="items[{{ $i }}][variant_id]"><option value="">— Pilih produk —</option>
                    @foreach($line['candidates'] as $candidate)<option value="{{ $candidate['id'] }}" @selected($variantId === $candidate['id'])>{{ $candidate['label'] }} ({{ round($candidate['score'] * 100) }}%)</option>@endforeach
                    <optgroup label="Semua produk">@foreach($catalog as $product)<option value="{{ $product['id'] }}" @selected($variantId === $product['id'])>{{ $product['label'] }}</option>@endforeach</optgroup></select></td>
                <td class="text-right"><input type="number" step="any" min="0" name="items[{{ $i }}][quantity]" value="{{ old("items.$i.quantity", $line['quantity']) }}" style="width:90px"></td>
                <td class="text-right"><input type="number" step="any" min="0" name="items[{{ $i }}][unit_cost]" value="{{ old("items.$i.unit_cost", $line['unit_cost']) }}" style="width:120px"></td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
    @if($scan['total'])<p class="muted">Total di nota: Rp {{ number_format($scan['total'],0,',','.') }}</p>@endif
    @if(session('duplicate_invoice'))<label><input type="checkbox" name="confirm_duplicate" value="1"> Tetap buat meskipun nomor nota ini sudah tercatat</label>@endif
    <div style="display:flex;gap:10px;justify-content:flex-end"><button class="btn btn-primary">Buat draf pesanan beli</button></div>
</form>
@endsection
