<!doctype html>
@php
    $isWarehouse = (($currentOutlet->location_type ?? 'outlet') === 'warehouse');
    $sidebarLinks = [
        ['group' => 'RINGKASAN', 'label' => 'Ringkasan', 'href' => route('dashboard'), 'icon' => 'home', 'active' => request()->routeIs('dashboard')],
        ['group' => 'OPERASIONAL', 'label' => 'Kasir', 'href' => route('pos.index'), 'icon' => 'pos', 'active' => request()->routeIs('pos.*'), 'shortcut' => 'F2'],
        ['group' => 'OPERASIONAL', 'label' => 'Penjualan', 'href' => route('sales.index'), 'icon' => 'sales', 'active' => request()->routeIs('sales.*')],
        ['group' => 'OPERASIONAL', 'label' => 'Shift kasir', 'href' => route('shifts.index'), 'icon' => 'clock', 'active' => request()->routeIs('shifts.*')],
        ['group' => 'OPERASIONAL', 'label' => 'Absen karyawan', 'href' => route('attendance.clock'), 'icon' => 'clock', 'active' => request()->routeIs('attendance.clock')],
        ['group' => 'PRODUK & STOK', 'label' => 'Produk & persediaan', 'href' => route('products.index'), 'icon' => 'box', 'active' => request()->routeIs('products.*', 'batches.*')],
        ['group' => 'PRODUK & STOK', 'label' => 'Nomor seri & garansi', 'href' => route('serials.index'), 'icon' => 'check', 'active' => request()->routeIs('serials.*')],
        ['group' => 'ANGGOTA & HARGA', 'label' => 'Anggota', 'href' => route('customers.index'), 'icon' => 'users', 'active' => request()->routeIs('customers.*')],
    ];
    if ($isWarehouse) {
        $sidebarLinks = array_values(array_filter($sidebarLinks, fn ($link) => ! in_array($link['label'], ['Kasir', 'Shift kasir'], true)));
    }
    if (in_array($currentRole->key ?? '', ['owner', 'manager'], true)) {
        $sidebarLinks[] = ['group' => 'OPERASIONAL', 'label' => 'Pengeluaran', 'href' => route('expenses.index'), 'icon' => 'receipt', 'active' => request()->routeIs('expenses.*')];
        $sidebarLinks[] = ['group' => 'OPERASIONAL', 'label' => 'Rekonsiliasi', 'href' => route('reconciliations.index'), 'icon' => 'check', 'active' => request()->routeIs('reconciliations.*')];
        $sidebarLinks[] = ['group' => 'ANGGOTA & HARGA', 'label' => 'Umur piutang', 'href' => route('customers.aging'), 'icon' => 'clock', 'active' => request()->routeIs('customers.aging')];
        $sidebarLinks[] = ['group' => 'PRODUK & STOK', 'label' => 'Paket / kit', 'href' => route('kits.index'), 'icon' => 'box', 'active' => request()->routeIs('kits.*')];
        $sidebarLinks[] = ['group' => 'ASET & TIM', 'label' => 'Aset usaha', 'href' => route('assets.index'), 'icon' => 'wallet', 'active' => request()->routeIs('assets.*')];
        $sidebarLinks[] = ['group' => 'ANGGOTA & HARGA', 'label' => 'Promo & harga', 'href' => route('promos.index'), 'icon' => 'check', 'active' => request()->routeIs('promos.*')];
        $sidebarLinks[] = ['group' => 'ANGGOTA & HARGA', 'label' => 'Loyalitas & voucher', 'href' => route('loyalty.index'), 'icon' => 'check', 'active' => request()->routeIs('loyalty.*')];
        $sidebarLinks[] = ['group' => 'ANGGOTA & HARGA', 'label' => 'PIN diskon', 'href' => route('approval-pin.edit'), 'icon' => 'check', 'active' => request()->routeIs('approval-pin.*')];
        $sidebarLinks[] = ['group' => 'ANGGOTA & HARGA', 'label' => 'Kelompok harga', 'href' => route('price-groups.index'), 'icon' => 'wallet', 'active' => request()->routeIs('price-groups.*')];
        $sidebarLinks[] = ['group' => 'ANGGOTA & HARGA', 'label' => 'Penawaran harga', 'href' => route('quotations.index'), 'icon' => 'receipt', 'active' => request()->routeIs('quotations.*')];
        $sidebarLinks[] = ['group' => 'CICILAN SYARIAH', 'label' => 'Akad cicilan', 'href' => route('installments.index'), 'icon' => 'receipt', 'active' => request()->routeIs('installments.index', 'installments.create', 'installments.show')];
        $sidebarLinks[] = ['group' => 'CICILAN SYARIAH', 'label' => 'Simulasi cicilan', 'href' => route('installments.simulate'), 'icon' => 'check', 'active' => request()->routeIs('installments.simulate')];
        $sidebarLinks[] = ['group' => 'CICILAN SYARIAH', 'label' => 'Pengaturan cicilan', 'href' => route('installments.settings'), 'icon' => 'wallet', 'active' => request()->routeIs('installments.settings*')];
        $sidebarLinks[] = ['group' => 'SEWA ALAT', 'label' => 'Transaksi sewa', 'href' => route('rentals.index'), 'icon' => 'receipt', 'active' => request()->routeIs('rentals.index', 'rentals.create', 'rentals.show')];
        $sidebarLinks[] = ['group' => 'SEWA ALAT', 'label' => 'Daftar alat sewa', 'href' => route('rentals.items'), 'icon' => 'box', 'active' => request()->routeIs('rentals.items*', 'rentals.units.*')];
        $sidebarLinks[] = ['group' => 'SEWA ALAT', 'label' => 'Laporan sewa', 'href' => route('rentals.report'), 'icon' => 'check', 'active' => request()->routeIs('rentals.report')];
        $sidebarLinks[] = ['group' => 'PENGATURAN', 'label' => 'Import & ekspor', 'href' => route('data-transfer.index'), 'icon' => 'box', 'active' => request()->routeIs('data-transfer.*')];
        $sidebarLinks[] = ['group' => 'MENU & KATALOG', 'label' => 'Toko online', 'href' => route('catalog.settings.edit'), 'icon' => 'home', 'active' => request()->routeIs('catalog.settings.*')];
        $sidebarLinks[] = ['group' => 'MENU & KATALOG', 'label' => 'Menu & resep', 'href' => route('recipes.index'), 'icon' => 'receipt', 'active' => request()->routeIs('recipes.*')];
        $sidebarLinks[] = ['group' => 'ASET & TIM', 'label' => 'Karyawan', 'href' => route('employees.index'), 'icon' => 'team', 'active' => request()->routeIs('employees.*')];
        $sidebarLinks[] = ['group' => 'ASET & TIM', 'label' => 'Payroll', 'href' => route('payroll.index'), 'icon' => 'wallet', 'active' => request()->routeIs('payroll.*')];
        $sidebarLinks[] = ['group' => 'ASET & TIM', 'label' => 'Absensi harian', 'href' => route('attendance.index'), 'icon' => 'clock', 'active' => request()->routeIs('attendance.index')];
        $sidebarLinks[] = ['group' => 'ASET & TIM', 'label' => 'Cuti & lembur', 'href' => route('attendance.requests'), 'icon' => 'check', 'active' => request()->routeIs('attendance.requests')];
        $sidebarLinks[] = ['group' => 'ASET & TIM', 'label' => 'Rekap absensi', 'href' => route('attendance.recap'), 'icon' => 'receipt', 'active' => request()->routeIs('attendance.recap')];
        $sidebarLinks[] = ['group' => 'ASET & TIM', 'label' => 'Pengaturan absensi', 'href' => route('attendance.settings'), 'icon' => 'team', 'active' => request()->routeIs('attendance.settings')];
        if (($currentRole->key ?? '') === 'owner') {
            $sidebarLinks[] = ['group' => 'PENGATURAN', 'label' => 'Pengaturan usaha', 'href' => route('settings.edit'), 'icon' => 'grid', 'active' => request()->routeIs('settings.*')];
            $sidebarLinks[] = ['group' => 'PENGATURAN', 'label' => 'Audit log', 'href' => route('audit-logs.index'), 'icon' => 'check', 'active' => request()->routeIs('audit-logs.*')];
            $sidebarLinks[] = ['group' => 'PENGATURAN', 'label' => 'Pembayaran QRIS', 'href' => route('payment-gateway.edit'), 'icon' => 'wallet', 'active' => request()->routeIs('payment-gateway.*')];
        }
        $sidebarLinks[] = ['group' => 'ASET & TIM', 'label' => 'Outlet', 'href' => route('outlets.index'), 'icon' => 'home', 'active' => request()->routeIs('outlets.*')];
        $sidebarLinks[] = ['group' => 'ASET & TIM', 'label' => 'Tim usaha', 'href' => route('staff.index'), 'icon' => 'team', 'active' => request()->routeIs('staff.*')];
    }
    if (in_array($currentRole->key ?? '', ['owner', 'manager', 'warehouse'], true)) {
        $sidebarLinks[] = ['group' => 'PRODUK & STOK', 'label' => 'Opname & transfer stok', 'href' => route('stock-counts.index'), 'icon' => 'box', 'active' => request()->routeIs('stock-counts.*', 'stock-transfers.*')];
        $sidebarLinks[] = ['group' => 'PEMBELIAN', 'label' => 'Pesanan beli', 'href' => route('purchasing.index'), 'icon' => 'receipt', 'active' => request()->routeIs('purchasing.index', 'purchasing.create', 'purchasing.show')];
        if (in_array($currentRole->key ?? '', ['owner', 'manager'], true)) {
            $sidebarLinks[] = ['group' => 'PEMBELIAN', 'label' => 'Umur hutang', 'href' => route('purchasing.aging'), 'icon' => 'clock', 'active' => request()->routeIs('purchasing.aging')];
        }
        $sidebarLinks[] = ['group' => 'PEMBELIAN', 'label' => 'Supplier', 'href' => route('purchasing.suppliers'), 'icon' => 'wallet', 'active' => request()->routeIs('purchasing.suppliers')];
    }
    if (in_array($currentRole->key ?? '', ['owner', 'manager'], true)) {
        $sidebarLinks[] = ['group' => 'LAPORAN', 'label' => 'Neraca', 'href' => route('reports.balance-sheet'), 'icon' => 'wallet', 'active' => request()->routeIs('reports.balance-sheet', 'reports.equity.*')];
        $sidebarLinks[] = ['group' => 'LAPORAN', 'label' => 'Tutup periode', 'href' => route('reports.periods'), 'icon' => 'check', 'active' => request()->routeIs('reports.periods*')];
        $sidebarLinks[] = ['group' => 'LAPORAN', 'label' => 'Buku besar', 'href' => route('ledger.index'), 'icon' => 'receipt', 'active' => request()->routeIs('ledger.*')];
        $sidebarLinks[] = ['group' => 'LAPORAN', 'label' => 'Jurnal', 'href' => route('journals.index'), 'icon' => 'receipt', 'active' => request()->routeIs('journals.*')];
        $sidebarLinks[] = ['group' => 'LAPORAN', 'label' => 'Daftar akun', 'href' => route('accounts.index'), 'icon' => 'grid', 'active' => request()->routeIs('accounts.*')];
        $sidebarLinks[] = ['group' => 'LAPORAN', 'label' => 'Arus kas', 'href' => route('reports.cash-flow'), 'icon' => 'wallet', 'active' => request()->routeIs('reports.cash-flow')];
        if (request()->attributes->get('tenant') && \App\Support\SaleTax::settings(request()->attributes->get('tenant'))['enabled']) {
            $sidebarLinks[] = ['group' => 'LAPORAN', 'label' => 'Laporan PPN', 'href' => route('reports.ppn'), 'icon' => 'receipt', 'active' => request()->routeIs('reports.ppn*')];
        }
        $sidebarLinks[] = ['group' => 'LAPORAN', 'label' => 'Laba rugi', 'href' => route('reports.profit-loss'), 'icon' => 'sales', 'active' => request()->routeIs('reports.profit-loss')];
    }
    if (in_array($currentRole->key ?? '', ['owner', 'manager'], true)) {
        $sidebarLinks[] = ['group' => 'BANTUAN', 'label' => 'Bantuan', 'href' => route('support.index'), 'icon' => 'check', 'active' => request()->routeIs('support.*')];
    }
    if (auth()->user() && \Illuminate\Support\Facades\DB::table('users')->where('id', auth()->id())->where('is_platform_admin', true)->exists()) {
        $sidebarLinks[] = ['group' => 'BANTUAN', 'label' => 'Panel master', 'href' => route('platform.dashboard'), 'icon' => 'grid', 'active' => false];
    }
    $sidebarLinks[] = ['group' => 'BANTUAN', 'label' => 'Fitur dalam PRD', 'href' => route('features.index'), 'icon' => 'grid', 'active' => request()->routeIs('features.*')];
    $ui = [
        'sidebar' => [
            'businessName' => $currentTenant->name ?? 'Usaha bersama',
            'outletName' => $currentOutlet->name ?? 'Outlet utama',
            'userName' => auth()->user()->name ?? 'Pengguna',
            'roleName' => $currentRole->name ?? 'Anggota',
            'logoutUrl' => route('logout'),
            'logoutToken' => csrf_token(),
            'links' => $sidebarLinks,
        ],
        'topbar' => [
            'crumb' => trim(strip_tags($__env->yieldContent('crumb', 'Ringkasan'))),
            'dateLabel' => now()->locale('id')->translatedFormat('l, d F Y'),
            'links' => $sidebarLinks,
            'userName' => auth()->user()->name ?? '',
            'lowStockCount' => (int) trim(strip_tags($__env->yieldContent('low_stock', '0'))),
            'productsUrl' => route('products.index'),
        ],
    ];
@endphp
<html lang="id">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Dashboard') · R Kasir</title>
    @include('partials.theme-script')
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    @vite('resources/js/app.js')
    @stack('head')
</head>
<body>
    <div class="app-shell">
        <div id="coop-sidebar"></div>
        <main class="main-area">
            <div id="coop-topbar"></div>
            <section class="page-content">
                @if(session('success'))<div class="alert success">{{ session('success') }}<button onclick="this.parentElement.remove()">×</button></div>@endif
                @if($errors->any())<div class="alert error"><div><b>Periksa lagi datanya:</b><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div><button onclick="this.parentElement.remove()">×</button></div>@endif
                @yield('content')
            </section>
        </main>
    </div>
    <script>window.rKasirUi = @json($ui);</script>
    @stack('scripts')
</body>
</html>
