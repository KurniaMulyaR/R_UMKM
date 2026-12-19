@extends('layouts.app')
@section('title','Pesanan '.$order->order_number)
@section('crumb','Dine-in')
@section('content')
@php $rp = fn ($n) => 'Rp '.number_format($n, 0, ',', '.'); $isOpen = $order->status === 'open'; $labels = \App\Support\DineIn::ITEM_STATUSES; @endphp
<div class="page-heading"><div><div class="eyebrow">DINE-IN</div><h1>{{ $order->order_number }} · {{ $table?->name ?? 'Tanpa meja' }}</h1><p>{{ $isOpen ? 'Terbuka' : ucfirst($order->status) }} · Belum dibayar {{ $rp($subtotal) }} (sebelum diskon dan PPN)</p></div><a class="btn btn-secondary" href="{{ route('dinein.tables') }}">Denah meja</a></div>
@if(session('success'))<div class="alert success">{{ session('success') }}@if(session('paid_sale_id')) <a href="{{ route('documents.thermal', ['id' => session('paid_sale_id')]) }}" target="_blank" rel="noopener">Cetak struk</a>@endif</div>@endif
@if($errors->any())<div class="alert error">{{ $errors->first() }}</div>@endif
<div class="card section-card"><h2>Item pesanan</h2><div class="table-wrap"><table><thead><tr><th>MENU</th><th>JUMLAH</th><th class="text-right">HARGA</th><th>TAGIHAN</th><th>STATUS</th><th></th></tr></thead><tbody>
@forelse($items as $item)
<tr @style(['opacity:.5' => $item->status === 'cancelled'])>
<td class="td-main">{{ $item->name }}@foreach($item->modifier_list as $mod)<span class="td-sub">+ {{ $mod['name'] }}@if($mod['price_delta'] > 0) ({{ $rp($mod['price_delta']) }})@endif</span>@endforeach @if($item->note)<span class="td-sub">Catatan: {{ $item->note }}</span>@endif @if($item->cancel_reason)<span class="td-sub">Batal: {{ $item->cancel_reason }}</span>@endif</td>
<td>@if($item->status === 'draft' && $isOpen)<form method="post" action="{{ route('dinein.items.update', [$order->id, $item->id]) }}" style="display:flex;gap:4px">@csrf @method('put')<input type="number" name="quantity" min="0.5" step="0.5" value="{{ (float) $item->quantity }}" style="width:70px"><button class="btn btn-secondary">OK</button></form>@else{{ (float) $item->quantity }}@endif</td>
<td class="money text-right">{{ $rp($item->quantity * $item->unit_price) }}</td>
<td>@if($isOpen && $item->status !== 'cancelled' && ! $item->sale_id)<form method="post" action="{{ route('dinein.items.update', [$order->id, $item->id]) }}" style="display:flex;gap:4px">@csrf @method('put')<input name="bill_label" maxlength="40" list="bill-labels" value="{{ $item->bill_label }}" placeholder="Semua" style="width:90px"><button class="btn btn-secondary">OK</button></form>@else{{ $item->bill_label }}@endif</td>
<td>{{ $item->sale_id ? 'Dibayar' : ($labels[$item->status] ?? $item->status) }}</td>
<td>@if($isOpen && $item->status === 'draft')<form method="post" action="{{ route('dinein.items.remove', [$order->id, $item->id]) }}">@csrf @method('delete')<button class="btn btn-secondary">Hapus</button></form>
@elseif($isOpen && $item->status !== 'cancelled' && ! $item->sale_id)<form method="post" action="{{ route('dinein.items.cancel', [$order->id, $item->id]) }}" style="display:flex;gap:4px" onsubmit="return confirm('Batalkan item yang sudah dikirim ke dapur?')">@csrf<input name="reason" required minlength="3" maxlength="255" placeholder="Alasan batal" style="width:130px"><button class="btn btn-secondary">Batal</button></form>@endif</td></tr>
@empty<tr><td colspan="6" class="muted">Belum ada item. Pilih menu di bawah.</td></tr>@endforelse
</tbody></table></div>
<datalist id="bill-labels">@foreach($billLabels as $label)<option value="{{ $label }}">@endforeach</datalist>
@if($isOpen)<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px">
<form method="post" action="{{ route('dinein.send', $order->id) }}">@csrf<button class="btn btn-primary" @disabled(! $hasDraft)>Kirim ke dapur</button></form>
<form method="post" action="{{ route('dinein.bill-request', $order->id) }}">@csrf<button class="btn btn-secondary">{{ $order->bill_requested_at ? 'Batal minta bill' : 'Minta bill' }}</button></form>
<form method="post" action="{{ route('dinein.close', $order->id) }}" onsubmit="return confirm('Kosongkan meja? Hanya bisa jika tidak ada item aktif.')">@csrf<button class="btn btn-secondary">Kosongkan meja</button></form></div>@endif</div>
@if($isOpen)
<div class="card form-card" style="margin-top:12px"><h2>Tambah menu</h2>
<form method="post" action="{{ route('dinein.items.add', $order->id) }}" class="form-grid" style="grid-template-columns:repeat(3,1fr);align-items:end" id="add-item">@csrf
<label>Menu<select name="variant_id" id="menu-select" required><option value="">Pilih menu</option>@foreach($menu as $category => $rows)<optgroup label="{{ $category }}">@foreach($rows as $row)<option value="{{ $row->variant_id }}" data-product="{{ $row->product_id }}">{{ $row->name }}@if($row->variant_name && $row->variant_name !== 'Default') {{ $row->variant_name }}@endif</option>@endforeach</optgroup>@endforeach</select></label>
<label>Jumlah<input type="number" name="quantity" min="0.5" step="0.5" value="1" required></label>
<label>Tagihan <span class="optional">untuk pisah bayar</span><input name="bill_label" maxlength="40" list="bill-labels" placeholder="Mis. Andi"></label>
<label style="grid-column:1/-1">Catatan<input name="note" maxlength="255" placeholder="Mis. tidak pakai bawang"></label>
<div id="modifier-box" style="grid-column:1/-1"></div>
<div class="form-actions"><button class="btn btn-primary">Tambah</button></div></form></div>
<script>
(function(){var groups=@json($groups->map(fn($g)=>$g->values())), mods=@json($modifiers), select=document.getElementById('menu-select'), box=document.getElementById('modifier-box');
function esc(t){var d=document.createElement('div');d.textContent=t;return d.innerHTML;}
select.addEventListener('change',function(){var opt=select.options[select.selectedIndex];var pid=opt&&opt.dataset.product;var html='';(groups[pid]||[]).forEach(function(g){var multi=g.max_select!=1;html+='<fieldset><legend><b>'+esc(g.name)+'</b> <span class="muted">'+(g.min_select>0?'wajib pilih '+g.min_select:'opsional')+(g.max_select>0?', maks '+g.max_select:'')+'</span></legend>';(mods[g.id]||[]).forEach(function(m){var price=Number(m.price_delta)>0?' (+Rp '+Number(m.price_delta).toLocaleString('id-ID')+')':'';html+='<label style="margin-right:12px"><input type="'+(multi?'checkbox':'radio')+'" name="modifier_ids[]" value="'+m.id+'"> '+esc(m.name)+price+'</label>';});html+='</fieldset>';});box.innerHTML=html;});})();
</script>
<div class="card form-card" style="margin-top:12px"><h2>Bayar</h2>
<form method="post" action="{{ route('dinein.pay', $order->id) }}" class="form-grid" style="grid-template-columns:repeat(3,1fr);align-items:end">@csrf
<input type="hidden" name="client_transaction_id" value="{{ $clientTransactionId }}">
<label>Yang dibayar<select name="bill_label"><option value="">Semua item belum dibayar</option>@foreach($billLabels as $label)<option value="{{ $label }}">Tagihan {{ $label }}</option>@endforeach</select></label>
<label>Metode<select name="method"><option value="cash">Tunai</option><option value="bank_transfer">Transfer bank</option><option value="qris_external">QRIS (konfirmasi manual)</option></select></label>
<label>Uang diterima (tunai)<input type="number" name="cash_received" min="0" step="1"></label>
<label>Pelanggan <span class="optional">opsional</span><select name="customer_id"><option value="">-</option>@foreach($customers as $customer)<option value="{{ $customer->id }}">{{ $customer->name }}</option>@endforeach</select></label>
<label>Diskon (Rp)<input type="number" name="discount" min="0" step="1"></label><label>PIN persetujuan diskon<input type="password" name="approval_pin" inputmode="numeric" maxlength="8"></label>
<div class="form-actions"><button class="btn btn-primary" @disabled($hasDraft)>Bayar</button></div></form>
@if($hasDraft)<p class="muted">Kirim item baru ke dapur dulu sebelum membayar.</p>@endif<p class="muted">Total akhir (promo, diskon, PPN) dihitung saat dibayar; stok bahan terpotong saat itu.</p></div>
<div class="card form-card" style="margin-top:12px;display:grid;grid-template-columns:1fr 1fr;gap:12px"><div><h2>Pindah meja</h2>
<form method="post" action="{{ route('dinein.move', $order->id) }}" style="display:flex;gap:8px">@csrf<select name="table_id" required><option value="">Meja kosong</option>@foreach($freeTables as $free)<option value="{{ $free->id }}">{{ $free->name }}</option>@endforeach</select><button class="btn btn-secondary">Pindah</button></form></div>
<div><h2>Gabung ke pesanan lain</h2><form method="post" action="{{ route('dinein.merge', $order->id) }}" style="display:flex;gap:8px" onsubmit="return confirm('Gabungkan semua item ke pesanan tujuan?')">@csrf<select name="into_order_id" required><option value="">Pilih pesanan</option>@foreach($otherOrders as $other)<option value="{{ $other->id }}">{{ $other->order_number }} · {{ $other->table_name ?? 'Tanpa meja' }}</option>@endforeach</select><button class="btn btn-secondary">Gabung</button></form></div></div>
@endif
@endsection
