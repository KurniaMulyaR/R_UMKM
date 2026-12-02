@php $p = $promo; @endphp
<form method="post" action="{{ $p ? route('promos.update', $p->id) : route('promos.store') }}" id="promo-form">@csrf @if($p) @method('PUT') @endif
    <div class="form-grid">
        <label>Nama promo<input name="name" required maxlength="160" value="{{ old('name', $p->name ?? '') }}" placeholder="Diskon 10% minuman"></label>
        <label>Jenis<select name="type" id="promo-type">@foreach($types as $k => $l)<option value="{{ $k }}" @selected(old('type', $p->type ?? 'discount') === $k)>{{ $l }}</option>@endforeach</select></label>
        <label data-hide-bundle>Berlaku untuk<select name="scope_type" id="promo-scope">@foreach($scopes as $k => $l)<option value="{{ $k }}" @selected(old('scope_type', $p->scope_type ?? 'all') === $k)>{{ $l }}</option>@endforeach</select></label>
        <label data-scope="product">Produk<select name="scope_id" data-scope-select="product"><option value="">Pilih produk</option>@foreach($products as $x)<option value="{{ $x->id }}" @selected(old('scope_id', $p->scope_id ?? '') === $x->id)>{{ $x->name }}</option>@endforeach</select></label>
        <label data-scope="category">Kategori<select name="scope_id" data-scope-select="category"><option value="">Pilih kategori</option>@foreach($categories as $x)<option value="{{ $x->id }}" @selected(old('scope_id', $p->scope_id ?? '') === $x->id)>{{ $x->name }}</option>@endforeach</select></label>
    </div>
    <div class="form-grid" data-type="discount">
        <label>Jenis diskon<select name="discount_kind"><option value="percent" @selected(old('discount_kind', $p->discount_kind ?? 'percent') === 'percent')>Persen (%)</option><option value="amount" @selected(old('discount_kind', $p->discount_kind ?? '') === 'amount')>Nominal (Rp per satuan)</option></select></label>
        <label>Besar diskon<input type="number" name="discount_value" min="0.01" step="0.01" value="{{ old('discount_value', $p->discount_value ?? '') }}"></label>
    </div>
    <div class="form-grid" data-type="bogo">
        <label>Beli (jumlah)<input type="number" name="buy_quantity" min="1" value="{{ old('buy_quantity', $p->buy_quantity ?? 2) }}"></label>
        <label>Gratis (jumlah)<input type="number" name="free_quantity" min="1" value="{{ old('free_quantity', $p->free_quantity ?? 1) }}"></label>
    </div>
    <div data-type="bundle">
        @php $rows = $p->bundle_rows ?? array_fill(0, 4, ['product_id' => '', 'quantity' => 1]); @endphp
        @foreach($rows as $i => $row)
        <div class="form-grid"><label>Produk paket {{ $i + 1 }}<select name="bundle[{{ $i }}][product_id]"><option value="">{{ $i < 2 ? 'Pilih produk' : 'Opsional' }}</option>@foreach($products as $x)<option value="{{ $x->id }}" @selected(old('bundle.'.$i.'.product_id', $row['product_id'] ?? '') === $x->id)>{{ $x->name }}</option>@endforeach</select></label>
        <label>Jumlah<input type="number" name="bundle[{{ $i }}][quantity]" min="1" value="{{ old('bundle.'.$i.'.quantity', $row['quantity'] ?? 1) }}"></label></div>
        @endforeach
        <label>Harga paket (Rp)<input type="number" name="bundle_price" min="1" step="1" value="{{ old('bundle_price', $p->bundle_price ?? '') }}"></label>
        <p class="optional">Paket berlaku bila semua produk ada di keranjang. Kasir memasukkan produk satuan seperti biasa dan potongannya dihitung otomatis. Paket dipakai hanya bila lebih hemat daripada promo lain pada barang yang sama.</p>
    </div>
    <div data-type="tier"><label>Tingkat harga (satu per baris: jumlah=harga per satuan)<textarea name="tiers_text" rows="3" placeholder="3=9000&#10;10=8000">{{ old('tiers_text', $p->tiers_text ?? '') }}</textarea></label></div>
    <div class="form-grid">
        <label>Mulai <span class="optional">opsional</span><input type="date" name="starts_on" value="{{ old('starts_on', $p->starts_on ?? '') }}"></label>
        <label>Sampai <span class="optional">opsional</span><input type="date" name="ends_on" value="{{ old('ends_on', $p->ends_on ?? '') }}"></label>
    </div>
    <label style="flex-direction:row;gap:8px;align-items:center"><input type="checkbox" name="is_stackable" value="1" @checked(old('is_stackable', $p->is_stackable ?? false))> Boleh digabung dengan potongan manual kasir</label>
    <p class="optional">Satu barang hanya memakai satu promo, yaitu yang potongannya paling besar. Untuk beli X gratis Y, kasir memasukkan semua unit (termasuk yang gratis) dan potongannya dihitung otomatis.</p>
    <div class="form-actions"><button class="btn btn-primary">Simpan promo</button></div>
</form>
<script>
(function () {
    var form = document.getElementById('promo-form'), type = document.getElementById('promo-type'), scope = document.getElementById('promo-scope');
    function sync() {
        form.querySelectorAll('[data-hide-bundle]').forEach(function (el) { el.style.display = type.value === 'bundle' ? 'none' : ''; });
        form.querySelectorAll('[data-type]').forEach(function (el) { el.style.display = el.dataset.type === type.value ? '' : 'none'; });
        form.querySelectorAll('[data-scope]').forEach(function (el) {
            var on = el.dataset.scope === scope.value && type.value !== 'bundle'; el.style.display = on ? '' : 'none';
            el.querySelector('select').disabled = !on;
        });
    }
    type.addEventListener('change', sync); scope.addEventListener('change', sync); sync();
})();
</script>
