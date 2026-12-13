@extends('layouts.app')
@section('title','Nomor seri & garansi')
@section('crumb','Nomor seri & garansi')
@section('content')
@php $isManager = in_array($currentRole->key ?? '', ['owner', 'manager'], true); @endphp
<div class="page-heading"><div><div class="eyebrow">LAYANAN SETELAH PENJUALAN</div><h1>Kartu item & garansi</h1><p>Daftarkan unit yang sudah terjual, simpan data pembelinya, lalu atur masa garansi.</p></div>
    @if($isManager)<button class="btn btn-primary" type="button" data-open-warranty-dialog="create-warranty-card">+ Buat kartu item</button>@endif</div>

@if($isManager)
<dialog id="create-warranty-card" class="sale-action-dialog warranty-card-dialog">
    <div class="sale-dialog-heading"><div><span class="eyebrow">KARTU ITEM BARU</span><h2>Daftarkan barang terjual</h2><p>Pencatatan kartu tidak membuat transaksi atau mengubah stok.</p></div><button type="button" class="sale-dialog-close" data-close-warranty-dialog aria-label="Tutup">×</button></div>
    <form method="post" action="{{ route('serial-cards.store') }}">@csrf
        <div class="warranty-form-section"><h3>Informasi barang &amp; pembeli</h3><div class="form-grid">
            <label>Produk<div class="warranty-product-picker" data-product-picker><input type="search" data-product-search required placeholder="Cari semua produk atau SKU" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false"><input type="hidden" name="variant_id" data-variant-id required><div class="warranty-product-results" role="listbox" hidden></div></div></label>
            <label>Nomor seri<input name="serial_number" required maxlength="120" placeholder="Masukkan nomor seri"></label>
            <label>Nama pembeli<input name="buyer_name" required maxlength="160" placeholder="Nama lengkap"></label>
            <label>Nomor telepon<input name="buyer_phone" required maxlength="32" placeholder="08xxxxxxxxxx"></label>
            <label class="warranty-full-field">Alamat pembeli<textarea name="buyer_address" rows="2" maxlength="1000" placeholder="Alamat pembeli"></textarea></label>
        </div></div>
        <div class="warranty-form-section"><h3>Informasi garansi</h3><div class="form-grid">
            <label>Mulai garansi<input type="date" name="warranty_starts_on" value="{{ now()->toDateString() }}" required></label>
            <label>Masa garansi<select name="warranty_months" required><option value="0">Tanpa garansi</option>@foreach([1,3,6,12,18,24,36,60,120] as $months)<option value="{{ $months }}">{{ $months }} bulan</option>@endforeach</select></label>
            <label class="warranty-full-field">Catatan <span class="optional">opsional</span><textarea name="notes" rows="2" maxlength="2000" placeholder="Catatan kondisi atau ketentuan garansi"></textarea></label>
        </div></div>
        <div class="sale-dialog-actions"><button type="button" class="btn btn-secondary" data-close-warranty-dialog>Batal</button><button class="btn btn-primary">Simpan kartu</button></div>
    </form>
</dialog>
<script type="application/json" id="warranty-product-options">@json($productOptions)</script>
@endif

<form class="card form-card" method="get" style="margin-bottom:16px"><div class="form-grid">
    <label>Cari kartu<input name="q" value="{{ $q }}" placeholder="Nomor seri, produk, atau pembeli"></label>
    <label>Status<select name="status"><option value="">Semua status</option><option value="active" @selected($status === 'active')>Aktif</option><option value="terminated" @selected($status === 'terminated')>Terminated</option></select></label>
</div><div class="form-actions"><button class="btn btn-primary">Cari</button></div></form>

<div class="card section-card"><div class="table-wrap"><table>
    <thead><tr><th>PRODUK</th><th>NOMOR SERI</th><th>PEMBELI</th><th>GARANSI</th><th>STATUS KARTU</th><th>AKSI</th></tr></thead><tbody>
    @forelse($cards as $card)
        @php $productLabel = $card->product_name.($card->variant_name && $card->variant_name !== 'Default' ? ' — '.$card->variant_name : ''); $variantChoice = $productLabel.' · '.($card->variant_sku ?: $card->product_sku); @endphp
        <tr>
            <td><b>{{ $card->product_name }}</b>@if($card->variant_name && $card->variant_name !== 'Default')<span class="td-sub">{{ $card->variant_name }}</span>@endif</td>
            <td>{{ $card->serial_number }}</td>
            <td><b>{{ $card->buyer_name }}</b><span class="td-sub">{{ $card->buyer_phone }}</span></td>
            <td>@if($card->warranty_months > 0)<b>{{ $card->warranty_months }} bulan</b><span class="td-sub">s.d. {{ \Illuminate\Support\Carbon::parse($card->warranty_until)->format('d M Y') }}</span>@else Tanpa garansi @endif</td>
            <td><span class="status {{ $card->status === 'active' ? 'warranty-active' : 'voided' }}">{{ $card->status === 'active' ? 'Aktif' : 'Terminated' }}</span></td>
            <td><div class="warranty-row-actions">
                <button class="sale-icon-action" type="button" data-open-warranty-dialog="detail-warranty-{{ $card->id }}" title="Detail" aria-label="Detail kartu">ⓘ</button>
                @if($isManager)
                    <button class="sale-icon-action" type="button" data-open-warranty-dialog="edit-warranty-{{ $card->id }}" title="Edit" aria-label="Edit kartu">✎</button>
                    <form method="post" action="{{ route('serial-cards.status', $card->id) }}">@csrf @method('PATCH')<input type="hidden" name="status" value="{{ $card->status === 'active' ? 'terminated' : 'active' }}"><button class="warranty-status-toggle {{ $card->status === 'active' ? '' : 'is-terminated' }}" title="{{ $card->status === 'active' ? 'Terminate kartu' : 'Aktifkan kartu' }}" aria-label="{{ $card->status === 'active' ? 'Terminate kartu' : 'Aktifkan kartu' }}"><span></span></button></form>
                @endif
            </div></td>
        </tr>
        <dialog id="detail-warranty-{{ $card->id }}" class="sale-action-dialog warranty-card-dialog">
            <div class="sale-dialog-heading"><div><span class="eyebrow">DETAIL KARTU ITEM</span><h2>{{ $card->serial_number }}</h2><p>{{ $productLabel }}</p></div><button type="button" class="sale-dialog-close" data-close-warranty-dialog aria-label="Tutup">×</button></div>
            <div class="warranty-detail-grid"><div><small>Nama pembeli</small><b>{{ $card->buyer_name }}</b></div><div><small>Nomor telepon</small><b>{{ $card->buyer_phone }}</b></div><div class="warranty-full-field"><small>Alamat</small><b>{{ $card->buyer_address ?: 'Belum diisi' }}</b></div><div><small>Mulai garansi</small><b>{{ \Illuminate\Support\Carbon::parse($card->warranty_starts_on)->format('d M Y') }}</b></div><div><small>Masa garansi</small><b>{{ $card->warranty_months > 0 ? $card->warranty_months.' bulan' : 'Tanpa garansi' }}</b></div><div><small>Berlaku sampai</small><b>{{ $card->warranty_until ? \Illuminate\Support\Carbon::parse($card->warranty_until)->format('d M Y') : '—' }}</b></div><div><small>Status kartu</small><b>{{ $card->status === 'active' ? 'Aktif' : 'Terminated' }}</b></div>@if($card->notes)<div class="warranty-full-field"><small>Catatan</small><b>{{ $card->notes }}</b></div>@endif</div>
            <div class="sale-dialog-actions"><button type="button" class="btn btn-primary" data-close-warranty-dialog>Tutup</button></div>
        </dialog>
        @if($isManager)
        <dialog id="edit-warranty-{{ $card->id }}" class="sale-action-dialog warranty-card-dialog">
            <div class="sale-dialog-heading"><div><span class="eyebrow">EDIT KARTU ITEM</span><h2>{{ $card->serial_number }}</h2><p>Perbarui data barang, pembeli, atau masa garansi.</p></div><button type="button" class="sale-dialog-close" data-close-warranty-dialog aria-label="Tutup">×</button></div>
            <form method="post" action="{{ route('serial-cards.update', $card->id) }}">@csrf @method('PUT')
                <div class="warranty-form-section"><h3>Informasi barang &amp; pembeli</h3><div class="form-grid">
                    <label>Produk<div class="warranty-product-picker" data-product-picker><input type="search" data-product-search value="{{ $variantChoice }}" required placeholder="Cari semua produk atau SKU" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false"><input type="hidden" name="variant_id" data-variant-id value="{{ $card->product_variant_id }}" required><div class="warranty-product-results" role="listbox" hidden></div></div></label>
                    <label>Nomor seri<input name="serial_number" value="{{ $card->serial_number }}" required maxlength="120"></label>
                    <label>Nama pembeli<input name="buyer_name" value="{{ $card->buyer_name }}" required maxlength="160"></label>
                    <label>Nomor telepon<input name="buyer_phone" value="{{ $card->buyer_phone }}" required maxlength="32"></label>
                    <label class="warranty-full-field">Alamat pembeli<textarea name="buyer_address" rows="2" maxlength="1000">{{ $card->buyer_address }}</textarea></label>
                </div></div>
                <div class="warranty-form-section"><h3>Informasi garansi</h3><div class="form-grid">
                    <label>Mulai garansi<input type="date" name="warranty_starts_on" value="{{ $card->warranty_starts_on }}" required></label>
                    <label>Masa garansi<select name="warranty_months" required><option value="0" @selected($card->warranty_months === 0)>Tanpa garansi</option>@foreach([1,3,6,12,18,24,36,60,120] as $months)<option value="{{ $months }}" @selected($card->warranty_months === $months)>{{ $months }} bulan</option>@endforeach</select></label>
                    <label class="warranty-full-field">Catatan <span class="optional">opsional</span><textarea name="notes" rows="2" maxlength="2000">{{ $card->notes }}</textarea></label>
                </div></div>
                <div class="sale-dialog-actions"><button type="button" class="btn btn-secondary" data-close-warranty-dialog>Batal</button><button class="btn btn-primary">Simpan perubahan</button></div>
            </form>
        </dialog>
        @endif
    @empty
        <tr><td colspan="6"><div class="empty-state"><div class="empty-icon">#</div><b>Belum ada kartu item</b><span>Buat kartu untuk menyimpan nomor seri, data pembeli, dan garansinya.</span></div></td></tr>
    @endforelse
    </tbody></table></div></div>
<div style="margin-top:16px">{{ $cards->links() }}</div>

<style>
.warranty-card-dialog{width:min(720px,calc(100vw - 28px));max-height:calc(100dvh - 32px);overflow-y:auto;padding:22px}
.warranty-card-dialog form{display:grid;gap:16px}.warranty-form-section{padding:15px;border:1px solid var(--line);border-radius:13px;background:var(--surface-2)}
.warranty-form-section h3{margin:0 0 12px;font-size:13px}.warranty-form-section .form-grid{margin:0}.warranty-full-field{grid-column:1/-1}
.warranty-detail-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;padding:18px 0}.warranty-detail-grid>div{display:grid;gap:4px;padding:12px;border:1px solid var(--line);border-radius:11px}.warranty-detail-grid small{color:var(--muted);font-size:11px}.warranty-detail-grid b{font-size:13px;overflow-wrap:anywhere}
.warranty-product-picker{position:relative}.warranty-product-results{position:absolute;z-index:5;top:calc(100% + 5px);left:0;right:0;max-height:230px;overflow:auto;padding:5px;border:1px solid var(--line);border-radius:11px;background:var(--surface);box-shadow:var(--shadow-lg)}.warranty-product-results[hidden]{display:none}.warranty-product-option{display:block;width:100%;padding:9px 10px;border:0;border-radius:7px;background:transparent;color:var(--ink);text-align:left;cursor:pointer}.warranty-product-option:hover,.warranty-product-option:focus{background:var(--surface-2)}.warranty-product-empty{padding:10px;color:var(--muted);font-size:12px}
.warranty-row-actions{display:flex;justify-content:flex-end;align-items:center;gap:6px}.warranty-row-actions form{margin:0}.warranty-status-toggle{width:36px;height:21px;padding:2px;border:0;border-radius:99px;background:#1b9a67;cursor:pointer}.warranty-status-toggle span{display:block;width:17px;height:17px;border-radius:50%;background:white;transform:translateX(15px);transition:transform .15s}.warranty-status-toggle.is-terminated{background:#98a2b3}.warranty-status-toggle.is-terminated span{transform:translateX(0)}
@media(max-width:620px){.warranty-card-dialog{padding:16px}.warranty-detail-grid{grid-template-columns:1fr}.warranty-full-field{grid-column:auto}}
</style>
<script>
(() => {
    const productOptions = JSON.parse(document.getElementById('warranty-product-options')?.textContent || '[]');
    document.querySelectorAll('[data-product-picker]').forEach((picker) => {
        const input = picker.querySelector('[data-product-search]');
        const hidden = picker.querySelector('[data-variant-id]');
        const results = picker.querySelector('.warranty-product-results');
        const closeResults = () => { results.hidden = true; input.setAttribute('aria-expanded', 'false'); };
        const showResults = () => {
            const query = input.value.trim().toLocaleLowerCase();
            const matches = productOptions.filter((option) => option.label.toLocaleLowerCase().includes(query)).slice(0, 30);
            results.replaceChildren();
            if (!matches.length) {
                const empty = document.createElement('div');
                empty.className = 'warranty-product-empty';
                empty.textContent = 'Produk tidak ditemukan.';
                results.append(empty);
            } else {
                matches.forEach((option) => {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'warranty-product-option';
                    button.setAttribute('role', 'option');
                    button.textContent = option.label;
                    button.addEventListener('click', () => {
                        input.value = option.label;
                        hidden.value = option.id;
                        input.setCustomValidity('');
                        closeResults();
                    });
                    results.append(button);
                });
            }
            results.hidden = false;
            input.setAttribute('aria-expanded', 'true');
        };
        input.setCustomValidity(hidden.value ? '' : 'Pilih produk dari hasil pencarian.');
        input.addEventListener('focus', showResults);
        input.addEventListener('input', () => {
            hidden.value = '';
            input.setCustomValidity('Pilih produk dari hasil pencarian.');
            showResults();
        });
        input.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') closeResults();
        });
    });
    document.addEventListener('click', (event) => {
        document.querySelectorAll('[data-product-picker]').forEach((picker) => {
            if (!picker.contains(event.target)) {
                picker.querySelector('.warranty-product-results').hidden = true;
                picker.querySelector('[data-product-search]').setAttribute('aria-expanded', 'false');
            }
        });
    });
    document.querySelectorAll('[data-open-warranty-dialog]').forEach((button) => button.addEventListener('click', () => document.getElementById(button.dataset.openWarrantyDialog)?.showModal()));
    document.querySelectorAll('[data-close-warranty-dialog]').forEach((button) => button.addEventListener('click', () => button.closest('dialog')?.close()));
})();
</script>
@endsection
