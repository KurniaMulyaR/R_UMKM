@php
    $moduleTabs = match ($moduleKey) {
        'sales' => [
            ['key' => 'pos', 'label' => 'Kasir', 'route' => 'pos.index'],
            ['key' => 'sales', 'label' => 'Riwayat penjualan', 'route' => 'sales.index'],
            ['key' => 'shifts', 'label' => 'Shift kasir', 'route' => 'shifts.index'],
        ],
        'inventory' => array_merge([
            ['key' => 'products', 'label' => 'Produk & persediaan', 'route' => 'products.index'],
        ], in_array($currentRole->key ?? '', ['owner', 'manager'], true) ? [
            ['key' => 'kits', 'label' => 'Paket / kit', 'route' => 'kits.index'],
        ] : [], [
            ['key' => 'serials', 'label' => 'Nomor seri & garansi', 'route' => 'serials.index'],
        ], in_array($currentRole->key ?? '', ['owner', 'manager', 'warehouse'], true) ? [
            ['key' => 'counts', 'label' => 'Opname stok', 'route' => 'stock-counts.index'],
            ['key' => 'transfers', 'label' => 'Transfer stok', 'route' => 'stock-transfers.index'],
        ] : []),
        'customers' => array_merge([
            ['key' => 'members', 'label' => 'Anggota', 'route' => 'customers.index'],
        ], in_array($currentRole->key ?? '', ['owner', 'manager'], true) ? [
            ['key' => 'aging', 'label' => 'Umur piutang', 'route' => 'customers.aging'],
            ['key' => 'pricing', 'label' => 'Harga & loyalitas', 'route' => 'pricing.index'],
            ['key' => 'groups', 'label' => 'Kelompok harga', 'route' => 'price-groups.index'],
            ['key' => 'quotations', 'label' => 'Penawaran harga', 'route' => 'quotations.index'],
        ] : []),
        'finance' => array_merge([
            ['key' => 'expenses', 'label' => 'Pengeluaran', 'route' => 'expenses.index'],
            ['key' => 'reconciliation', 'label' => 'Rekonsiliasi', 'route' => 'reconciliations.index'],
            ['key' => 'assets', 'label' => 'Aset usaha', 'route' => 'assets.index'],
            ['key' => 'balance', 'label' => 'Neraca', 'route' => 'reports.balance-sheet'],
            ['key' => 'periods', 'label' => 'Tutup periode', 'route' => 'reports.periods'],
            ['key' => 'ledger', 'label' => 'Buku besar', 'route' => 'ledger.index'],
            ['key' => 'journals', 'label' => 'Jurnal', 'route' => 'journals.index'],
            ['key' => 'accounts', 'label' => 'Daftar akun', 'route' => 'accounts.index'],
            ['key' => 'cashflow', 'label' => 'Arus kas', 'route' => 'reports.cash-flow'],
            ['key' => 'profit', 'label' => 'Laba rugi', 'route' => 'reports.profit-loss'],
        ], request()->attributes->get('tenant') && \App\Support\SaleTax::settings(request()->attributes->get('tenant'))['enabled'] ? [
            ['key' => 'vat', 'label' => 'Laporan PPN', 'route' => 'reports.ppn'],
        ] : []),
        'catalog' => [
            ['key' => 'recipes', 'label' => 'Menu & resep', 'route' => 'recipes.index'],
            ['key' => 'store', 'label' => 'Toko online', 'route' => 'catalog.settings.edit'],
        ],
        'settings' => array_merge(($currentRole->key ?? '') === 'owner' ? [
            ['key' => 'business', 'label' => 'Usaha', 'route' => 'settings.edit'],
            ['key' => 'payments', 'label' => 'Pembayaran QRIS', 'route' => 'payment-gateway.edit'],
            ['key' => 'audit', 'label' => 'Audit log', 'route' => 'audit-logs.index'],
        ] : [], [
            ['key' => 'team', 'label' => 'Tim usaha', 'route' => 'staff.index'],
            ['key' => 'outlets', 'label' => 'Outlet', 'route' => 'outlets.index'],
            ['key' => 'transfer', 'label' => 'Import & ekspor', 'route' => 'data-transfer.index'],
            ['key' => 'support', 'label' => 'Bantuan', 'route' => 'support.index'],
            ['key' => 'prd', 'label' => 'Fitur dalam PRD', 'route' => 'features.index'],
        ], auth()->user() && \Illuminate\Support\Facades\DB::table('users')->where('id', auth()->id())->where('is_platform_admin', true)->exists() ? [
            ['key' => 'platform', 'label' => 'Panel master', 'route' => 'platform.dashboard'],
        ] : []),
        'installments' => [
            ['key' => 'contracts', 'label' => 'Akad cicilan', 'route' => 'installments.index'],
            ['key' => 'simulation', 'label' => 'Simulasi', 'route' => 'installments.simulate'],
            ['key' => 'settings', 'label' => 'Pengaturan', 'route' => 'installments.settings'],
        ],
        'people' => array_merge(in_array($currentRole->key ?? '', ['owner', 'manager'], true) ? [
            ['key' => 'employees', 'label' => 'Karyawan', 'route' => 'employees.index'],
            ['key' => 'attendance', 'label' => 'Absensi harian', 'route' => 'attendance.index'],
            ['key' => 'requests', 'label' => 'Cuti & lembur', 'route' => 'attendance.requests'],
            ['key' => 'recap', 'label' => 'Rekap absensi', 'route' => 'attendance.recap'],
            ['key' => 'payroll', 'label' => 'Payroll', 'route' => 'payroll.index'],
            ['key' => 'advances', 'label' => 'Kasbon', 'route' => 'advances.index'],
            ['key' => 'settings', 'label' => 'Pengaturan absensi', 'route' => 'attendance.settings'],
        ] : [], [
            ['key' => 'clock', 'label' => 'Absen karyawan', 'route' => 'attendance.clock'],
        ]),
        'purchasing' => (in_array($currentRole->key ?? '', ['owner', 'manager'], true) ? [
            ['key' => 'orders', 'label' => 'Pesanan beli', 'route' => 'purchasing.index'],
            ['key' => 'suppliers', 'label' => 'Supplier', 'route' => 'purchasing.suppliers'],
            ['key' => 'aging', 'label' => 'Umur hutang', 'route' => 'purchasing.aging'],
        ] : [
            ['key' => 'orders', 'label' => 'Pesanan beli', 'route' => 'purchasing.index'],
            ['key' => 'suppliers', 'label' => 'Supplier', 'route' => 'purchasing.suppliers'],
        ]),
        'inbox' => array_merge([
            ['key' => 'chats', 'label' => 'Chat pelanggan', 'route' => 'inbox.index'],
        ], ($currentRole->key ?? '') === 'owner' ? [
            ['key' => 'settings', 'label' => 'Pengaturan WhatsApp', 'route' => 'inbox.settings'],
        ] : []),
        'rentals' => [
            ['key' => 'transactions', 'label' => 'Transaksi sewa', 'route' => 'rentals.index'],
            ['key' => 'items', 'label' => 'Daftar alat', 'route' => 'rentals.items'],
            ['key' => 'report', 'label' => 'Laporan', 'route' => 'rentals.report'],
        ],
        default => [],
    };
@endphp
<nav aria-label="{{ $moduleLabel }}" style="display:flex;gap:8px;flex-wrap:wrap;margin:0 0 18px">
    @foreach($moduleTabs as $item)
        <a class="btn {{ $moduleActive === $item['key'] ? 'btn-primary' : 'btn-secondary' }}" href="{{ route($item['route']) }}" @if($moduleActive === $item['key']) aria-current="page" @endif>{{ $item['label'] }}</a>
    @endforeach
</nav>
