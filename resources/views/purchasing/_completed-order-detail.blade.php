@php $qty = fn ($n) => rtrim(rtrim(number_format((float) $n, 4, ',', '.'), '0'), ','); @endphp
<div class="completed-order-summary">
    <div><span>Supplier</span><b>{{ $order->supplier_name }}</b></div>
    <div><span>Status</span><b>Selesai</b></div>
    <div><span>Tanggal pesanan</span><b>{{ \Illuminate\Support\Carbon::parse($order->created_at)->format('d M Y, H:i') }}</b></div>
    <div><span>Total</span><b>Rp {{ number_format($order->total, 0, ',', '.') }}</b></div>
</div>
<div class="table-wrap completed-order-items"><table>
    <thead><tr><th>BARANG</th><th>DIPESAN</th><th>DITERIMA</th><th>HARGA BELI</th><th class="text-right">JUMLAH</th></tr></thead>
    <tbody>
    @foreach($items as $item)
        <tr>
            <td class="td-main">{{ $item->name_snapshot }}<span class="td-sub">{{ $item->sku_snapshot }}</span></td>
            <td>{{ $qty($item->ordered_quantity) }}</td>
            <td>{{ $qty($item->received_quantity) }}</td>
            <td>Rp {{ number_format($item->unit_cost, 0, ',', '.') }}</td>
            <td class="money text-right">Rp {{ number_format($item->line_total, 0, ',', '.') }}</td>
        </tr>
    @endforeach
    </tbody>
</table></div>
