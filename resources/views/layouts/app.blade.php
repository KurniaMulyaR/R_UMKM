<!doctype html>
@php
    $isWarehouse = (($currentOutlet->location_type ?? 'outlet') === 'warehouse');
    $sidebarLinks = [
        ['group' => 'RINGKASAN', 'label' => 'Ringkasan', 'href' => route('dashboard'), 'icon' => 'home', 'active' => request()->routeIs('dashboard')],
        ['group' => 'OPERASIONAL', 'label' => 'Kasir', 'href' => route('pos.index'), 'icon' => 'pos', 'active' => request()->routeIs('pos.*'), 'shortcut' => 'F2'],
        ['group' => 'OPERASIONAL', 'label' => 'Penjualan', 'href' => route('sales.index'), 'icon' => 'sales', 'active' => request()->routeIs('sales.*')],
        ['group' => 'OPERASIONAL', 'label' => 'Shift kasir', 'href' => route('shifts.index'), 'icon' => 'clock', 'active' => request()->routeIs('shifts.*')],
        ['group' => 'DATA USAHA', 'label' => 'Produk & persediaan', 'href' => route('products.index'), 'icon' => 'box', 'active' => request()->routeIs('products.*')],
        ['group' => 'DATA USAHA', 'label' => 'Nomor seri & garansi', 'href' => route('serials.index'), 'icon' => 'check', 'active' => request()->routeIs('serials.*')],
        ['group' => 'DATA USAHA', 'label' => 'Anggota', 'href' => route('customers.index'), 'icon' => 'users', 'active' => request()->routeIs('customers.*')],
    ];
    if ($isWarehouse) {
        $sidebarLinks = array_values(array_filter($sidebarLinks, fn ($link) => ! in_array($link['label'], ['Kasir', 'Shift kasir'], true)));
    }
    if (in_array($currentRole->key ?? '', ['owner', 'manager'], true)) {
        $sidebarLinks[] = ['group' => 'OPERASIONAL', 'label' => 'Pengeluaran', 'href' => route('expenses.index'), 'icon' => 'receipt', 'active' => request()->routeIs('expenses.*')];
        $sidebarLinks[] = ['group' => 'OPERASIONAL', 'label' => 'Rekonsiliasi', 'href' => route('reconciliations.index'), 'icon' => 'check', 'active' => request()->routeIs('reconciliations.*')];
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Umur piutang', 'href' => route('customers.aging'), 'icon' => 'clock', 'active' => request()->routeIs('customers.aging')];
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Pesan ulang', 'href' => route('reorder.index'), 'icon' => 'box', 'active' => request()->routeIs('reorder.*')];
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Batch & kedaluwarsa', 'href' => route('batches.index'), 'icon' => 'clock', 'active' => request()->routeIs('batches.*')];
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Paket / kit', 'href' => route('kits.index'), 'icon' => 'box', 'active' => request()->routeIs('kits.*')];
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Opname stok', 'href' => route('stock-counts.index'), 'icon' => 'box', 'active' => request()->routeIs('stock-counts.*')];
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Aset usaha', 'href' => route('assets.index'), 'icon' => 'wallet', 'active' => request()->routeIs('assets.*')];
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Promo & harga', 'href' => route('promos.index'), 'icon' => 'check', 'active' => request()->routeIs('promos.*')];
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Loyalitas & voucher', 'href' => route('loyalty.index'), 'icon' => 'check', 'active' => request()->routeIs('loyalty.*')];
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'PIN diskon', 'href' => route('approval-pin.edit'), 'icon' => 'check', 'active' => request()->routeIs('approval-pin.*')];
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Kelompok harga', 'href' => route('price-groups.index'), 'icon' => 'wallet', 'active' => request()->routeIs('price-groups.*')];
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Penawaran harga', 'href' => route('quotations.index'), 'icon' => 'receipt', 'active' => request()->routeIs('quotations.*')];
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Import & ekspor', 'href' => route('data-transfer.index'), 'icon' => 'box', 'active' => request()->routeIs('data-transfer.*')];
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Toko online', 'href' => route('catalog.settings.edit'), 'icon' => 'home', 'active' => request()->routeIs('catalog.settings.*')];
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Menu & resep', 'href' => route('recipes.index'), 'icon' => 'receipt', 'active' => request()->routeIs('recipes.*')];
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Karyawan', 'href' => route('employees.index'), 'icon' => 'team', 'active' => request()->routeIs('employees.*')];
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Payroll', 'href' => route('payroll.index'), 'icon' => 'wallet', 'active' => request()->routeIs('payroll.*')];
        if (($currentRole->key ?? '') === 'owner') {
            $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Pengaturan usaha', 'href' => route('settings.edit'), 'icon' => 'grid', 'active' => request()->routeIs('settings.*')];
            $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Audit log', 'href' => route('audit-logs.index'), 'icon' => 'check', 'active' => request()->routeIs('audit-logs.*')];
            $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Pembayaran QRIS', 'href' => route('payment-gateway.edit'), 'icon' => 'wallet', 'active' => request()->routeIs('payment-gateway.*')];
        }
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Outlet', 'href' => route('outlets.index'), 'icon' => 'home', 'active' => request()->routeIs('outlets.*')];
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Tim usaha', 'href' => route('staff.index'), 'icon' => 'team', 'active' => request()->routeIs('staff.*')];
    }
    if (in_array($currentRole->key ?? '', ['owner', 'manager', 'warehouse'], true)) {
        $sidebarLinks[] = ['group' => 'DATA USAHA', 'label' => 'Transfer stok', 'href' => route('stock-transfers.index'), 'icon' => 'box', 'active' => request()->routeIs('stock-transfers.*')];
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
        $sidebarLinks[] = ['group' => 'PETA PRODUK', 'label' => 'Bantuan', 'href' => route('support.index'), 'icon' => 'check', 'active' => request()->routeIs('support.*')];
    }
    if (auth()->user() && \Illuminate\Support\Facades\DB::table('users')->where('id', auth()->id())->where('is_platform_admin', true)->exists()) {
        $sidebarLinks[] = ['group' => 'PETA PRODUK', 'label' => 'Panel master', 'href' => route('platform.dashboard'), 'icon' => 'grid', 'active' => false];
    }
    $sidebarLinks[] = ['group' => 'PETA PRODUK', 'label' => 'Fitur dalam PRD', 'href' => route('features.index'), 'icon' => 'grid', 'active' => request()->routeIs('features.*')];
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
