<!doctype html>
@php
    $isWarehouse = (($currentOutlet->location_type ?? 'outlet') === 'warehouse');
    $isOwnerOrManager = in_array($currentRole->key ?? '', ['owner', 'manager'], true);
    $sidebarLinks = [
        ['group' => 'RINGKASAN', 'label' => 'Ringkasan', 'href' => route('dashboard'), 'icon' => 'home', 'active' => request()->routeIs('dashboard')],
    ];
    if (! $isWarehouse) {
        $sidebarLinks[] = ['group' => 'OPERASIONAL', 'label' => 'Kasir & penjualan', 'href' => route('pos.index'), 'icon' => 'pos', 'active' => request()->routeIs('pos.*', 'sales.*', 'shifts.*'), 'shortcut' => 'F2'];
        $sidebarLinks[] = ['group' => 'OPERASIONAL', 'label' => 'Penjualan', 'href' => route('sales.index'), 'icon' => 'sales', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'OPERASIONAL', 'label' => 'Shift kasir', 'href' => route('shifts.index'), 'icon' => 'clock', 'active' => false, 'searchOnly' => true];
    }
    $sidebarLinks[] = ['group' => 'OPERASIONAL', 'label' => 'Produk & stok', 'href' => route('products.index'), 'icon' => 'box', 'active' => request()->routeIs('products.*', 'batches.*', 'kits.*', 'serials.*', 'stock-counts.*', 'stock-transfers.*')];
    if (! $isWarehouse && in_array($currentRole->key ?? '', ['owner', 'manager', 'cashier'], true) && isset($currentTenant->id)) {
        $inboxAttention = \App\Support\InboxSettings::attentionCounts($currentTenant->id);
        $sidebarLinks[] = ['group' => 'PELANGGAN & HARGA', 'label' => 'Kotak masuk'.($inboxAttention['unread'] > 0 ? ' ('.$inboxAttention['unread'].')' : ''), 'href' => route('inbox.index'), 'icon' => 'users', 'active' => request()->routeIs('inbox.*')];
    }
    if (! $isWarehouse && in_array($currentRole->key ?? '', ['owner', 'manager', 'cashier'], true) && isset($currentTenant->id)) {
        $newWebOrders = (int) \Illuminate\Support\Facades\DB::table('web_orders')->where('tenant_id', $currentTenant->id)->where('status', 'new')->count();
        if ($newWebOrders > 0) {
            $sidebarLinks[] = ['group' => 'PELANGGAN & HARGA', 'label' => 'Pesanan toko online ('.$newWebOrders.')', 'href' => route('weborders.index'), 'icon' => 'receipt', 'active' => request()->routeIs('weborders.*')];
        }
    }
    if ($isOwnerOrManager) {
        $sidebarLinks[] = ['group' => 'PELANGGAN & HARGA', 'label' => 'Anggota & harga', 'href' => route('customers.index'), 'icon' => 'users', 'active' => request()->routeIs('customers.*', 'pricing.*', 'promos.*', 'approval-pin.*', 'loyalty.*', 'price-groups.*', 'quotations.*')];
        $sidebarLinks[] = ['group' => 'KEUANGAN', 'label' => 'Asisten AI', 'href' => route('ai.index'), 'icon' => 'grid', 'active' => request()->routeIs('ai.*')];
        $sidebarLinks[] = ['group' => 'KEUANGAN', 'label' => 'Keuangan & pembukuan', 'href' => route('reports.profit-loss'), 'icon' => 'wallet', 'active' => request()->routeIs('expenses.*', 'reconciliations.*', 'assets.*', 'reports.*', 'ledger.*', 'journals.*', 'accounts.*')];
        $sidebarLinks[] = ['group' => 'SDM', 'label' => 'Karyawan & payroll', 'href' => route('employees.index'), 'icon' => 'team', 'active' => request()->routeIs('employees.*', 'attendance.*', 'payroll.*', 'advances.*')];
        $sidebarLinks[] = ['group' => 'OPERASIONAL', 'label' => 'Pembelian', 'href' => route('purchasing.index'), 'icon' => 'receipt', 'active' => request()->routeIs('purchasing.*')];
        $sidebarLinks[] = ['group' => 'LAYANAN USAHA', 'label' => 'Cicilan syariah', 'href' => route('installments.index'), 'icon' => 'receipt', 'active' => request()->routeIs('installments.*')];
        $sidebarLinks[] = ['group' => 'LAYANAN USAHA', 'label' => 'Sewa alat', 'href' => route('rentals.index'), 'icon' => 'receipt', 'active' => request()->routeIs('rentals.*')];
        $sidebarLinks[] = ['group' => 'LAYANAN USAHA', 'label' => 'Dine-in & dapur', 'href' => route('dinein.tables'), 'icon' => 'receipt', 'active' => request()->routeIs('dinein.*')];
        $sidebarLinks[] = ['group' => 'LAYANAN USAHA', 'label' => 'Menu & katalog', 'href' => route('recipes.index'), 'icon' => 'grid', 'active' => request()->routeIs('recipes.*', 'catalog.settings.*')];
        $sidebarLinks[] = ['group' => 'PENGATURAN', 'label' => 'Pengaturan & bantuan', 'href' => route(($currentRole->key ?? '') === 'owner' ? 'settings.edit' : 'staff.index'), 'icon' => 'grid', 'active' => request()->routeIs('settings.*', 'staff.*', 'outlets.*', 'payment-gateway.*', 'audit-logs.*', 'data-transfer.*', 'support.*', 'features.*')];
        $sidebarLinks[] = ['group' => 'PENGATURAN', 'label' => 'Paket awal usaha', 'href' => route('settings.starter-pack'), 'icon' => 'grid', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'LAYANAN USAHA', 'label' => 'Marketplace', 'href' => route('marketplace.index'), 'icon' => 'box', 'active' => request()->routeIs('marketplace.*'), 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'LAYANAN USAHA', 'label' => 'Media sosial', 'href' => route('social.index'), 'icon' => 'grid', 'active' => request()->routeIs('social.*'), 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'LAYANAN USAHA', 'label' => 'Iklan Meta', 'href' => route('ads.index'), 'icon' => 'grid', 'active' => request()->routeIs('ads.*'), 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'PENGATURAN', 'label' => 'Token REST API', 'href' => route('api-tokens.index'), 'icon' => 'grid', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'PENGATURAN', 'label' => 'Import & ekspor', 'href' => route('data-transfer.index'), 'icon' => 'box', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'LAYANAN USAHA', 'label' => 'Toko online', 'href' => route('catalog.settings.edit'), 'icon' => 'home', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'LAYANAN USAHA', 'label' => 'Pesanan toko online', 'href' => route('weborders.index'), 'icon' => 'home', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'LAYANAN USAHA', 'label' => 'Landing page, SEO & domain', 'href' => route('site.edit'), 'icon' => 'home', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'LAYANAN USAHA', 'label' => 'Komunitas', 'href' => route('community.index'), 'icon' => 'grid', 'active' => request()->routeIs('community.*'), 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'LAYANAN USAHA', 'label' => 'Sorotan UMKM Terbaik', 'href' => route('spotlight.index'), 'icon' => 'grid', 'active' => request()->routeIs('spotlight.*'), 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'LAYANAN USAHA', 'label' => 'Menu & resep', 'href' => route('recipes.index'), 'icon' => 'receipt', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'KEUANGAN', 'label' => 'Pengeluaran', 'href' => route('expenses.index'), 'icon' => 'receipt', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'KEUANGAN', 'label' => 'Rekonsiliasi', 'href' => route('reconciliations.index'), 'icon' => 'check', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'KEUANGAN', 'label' => 'Aset usaha', 'href' => route('assets.index'), 'icon' => 'wallet', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'KEUANGAN', 'label' => 'Neraca', 'href' => route('reports.balance-sheet'), 'icon' => 'wallet', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'KEUANGAN', 'label' => 'Tutup periode', 'href' => route('reports.periods'), 'icon' => 'check', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'KEUANGAN', 'label' => 'Buku besar', 'href' => route('ledger.index'), 'icon' => 'receipt', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'KEUANGAN', 'label' => 'Jurnal', 'href' => route('journals.index'), 'icon' => 'receipt', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'KEUANGAN', 'label' => 'Daftar akun', 'href' => route('accounts.index'), 'icon' => 'grid', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'KEUANGAN', 'label' => 'Arus kas', 'href' => route('reports.cash-flow'), 'icon' => 'wallet', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'KEUANGAN', 'label' => 'Laba rugi', 'href' => route('reports.profit-loss'), 'icon' => 'sales', 'active' => false, 'searchOnly' => true];
        if (request()->attributes->get('tenant') && \App\Support\SaleTax::settings(request()->attributes->get('tenant'))['enabled']) {
            $sidebarLinks[] = ['group' => 'KEUANGAN', 'label' => 'Laporan PPN', 'href' => route('reports.ppn'), 'icon' => 'receipt', 'active' => false, 'searchOnly' => true];
        }
        $sidebarLinks[] = ['group' => 'PELANGGAN & HARGA', 'label' => 'Umur piutang', 'href' => route('customers.aging'), 'icon' => 'clock', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'PELANGGAN & HARGA', 'label' => 'Harga & loyalitas', 'href' => route('pricing.index'), 'icon' => 'check', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'PELANGGAN & HARGA', 'label' => 'Kelompok harga', 'href' => route('price-groups.index'), 'icon' => 'wallet', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'PELANGGAN & HARGA', 'label' => 'Penawaran harga', 'href' => route('quotations.index'), 'icon' => 'receipt', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'OPERASIONAL', 'label' => 'Paket / kit', 'href' => route('kits.index'), 'icon' => 'box', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'OPERASIONAL', 'label' => 'Nomor seri & garansi', 'href' => route('serials.index'), 'icon' => 'check', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'OPERASIONAL', 'label' => 'Opname stok', 'href' => route('stock-counts.index'), 'icon' => 'box', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'OPERASIONAL', 'label' => 'Transfer stok', 'href' => route('stock-transfers.index'), 'icon' => 'box', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'PENGATURAN', 'label' => 'Outlet', 'href' => route('outlets.index'), 'icon' => 'home', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'PENGATURAN', 'label' => 'Tim usaha', 'href' => route('staff.index'), 'icon' => 'team', 'active' => false, 'searchOnly' => true];
        if (($currentRole->key ?? '') === 'owner') {
            $sidebarLinks[] = ['group' => 'PENGATURAN', 'label' => 'Audit log', 'href' => route('audit-logs.index'), 'icon' => 'check', 'active' => false, 'searchOnly' => true];
            $sidebarLinks[] = ['group' => 'PENGATURAN', 'label' => 'Pembayaran QRIS', 'href' => route('payment-gateway.edit'), 'icon' => 'wallet', 'active' => false, 'searchOnly' => true];
        }
        $sidebarLinks[] = ['group' => 'PENGATURAN', 'label' => 'Bantuan', 'href' => route('support.index'), 'icon' => 'check', 'active' => false, 'searchOnly' => true];
    } elseif ($isWarehouse) {
        $sidebarLinks[] = ['group' => 'OPERASIONAL', 'label' => 'Opname stok', 'href' => route('stock-counts.index'), 'icon' => 'box', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'OPERASIONAL', 'label' => 'Transfer stok', 'href' => route('stock-transfers.index'), 'icon' => 'box', 'active' => false, 'searchOnly' => true];
        $sidebarLinks[] = ['group' => 'OPERASIONAL', 'label' => 'Pembelian', 'href' => route('purchasing.index'), 'icon' => 'receipt', 'active' => request()->routeIs('purchasing.*')];
        $sidebarLinks[] = ['group' => 'OPERASIONAL', 'label' => 'Supplier', 'href' => route('purchasing.suppliers'), 'icon' => 'users', 'active' => false, 'searchOnly' => true];
    } else {
        $sidebarLinks[] = ['group' => 'SDM', 'label' => 'Absen karyawan', 'href' => route('attendance.clock'), 'icon' => 'clock', 'active' => request()->routeIs('attendance.clock')];
    }
    if (auth()->user() && \Illuminate\Support\Facades\DB::table('users')->where('id', auth()->id())->where('is_platform_admin', true)->exists()) {
        $sidebarLinks[] = ['group' => 'PENGATURAN', 'label' => 'Panel master', 'href' => route('platform.dashboard'), 'icon' => 'grid', 'active' => request()->routeIs('platform.*'), 'searchOnly' => true];
    }
    $sidebarLinks[] = ['group' => 'PENGATURAN', 'label' => 'Fitur dalam PRD', 'href' => route('features.index'), 'icon' => 'grid', 'active' => request()->routeIs('features.*'), 'searchOnly' => true];
    $moduleKey = null;
    $moduleActive = null;
    $moduleLabel = '';
    if (request()->routeIs('pos.*', 'sales.*', 'shifts.*')) {
        $moduleKey = 'sales'; $moduleLabel = 'Kasir & penjualan';
        $moduleActive = request()->routeIs('pos.*') ? 'pos' : (request()->routeIs('shifts.*') ? 'shifts' : 'sales');
    } elseif (request()->routeIs('products.*', 'batches.*', 'kits.*', 'serials.*', 'stock-counts.*', 'stock-transfers.*')) {
        $moduleKey = 'inventory'; $moduleLabel = 'Produk & stok';
        $moduleActive = request()->routeIs('kits.*') ? 'kits' : (request()->routeIs('serials.*') ? 'serials' : (request()->routeIs('stock-counts.*') ? 'counts' : (request()->routeIs('stock-transfers.*') ? 'transfers' : 'products')));
    } elseif (request()->routeIs('customers.*', 'pricing.*', 'promos.*', 'approval-pin.*', 'loyalty.*', 'price-groups.*', 'quotations.*')) {
        $moduleKey = 'customers'; $moduleLabel = 'Anggota & harga';
        $moduleActive = request()->routeIs('customers.aging') ? 'aging' : (request()->routeIs('pricing.*', 'promos.*', 'approval-pin.*', 'loyalty.*') ? 'pricing' : (request()->routeIs('price-groups.*') ? 'groups' : (request()->routeIs('quotations.*') ? 'quotations' : 'members')));
    } elseif (request()->routeIs('expenses.*', 'reconciliations.*', 'assets.*', 'reports.*', 'ledger.*', 'journals.*', 'accounts.*')) {
        $moduleKey = 'finance'; $moduleLabel = 'Keuangan & pembukuan';
        if (request()->routeIs('expenses.*')) $moduleActive = 'expenses';
        elseif (request()->routeIs('reconciliations.*')) $moduleActive = 'reconciliation';
        elseif (request()->routeIs('assets.*')) $moduleActive = 'assets';
        elseif (request()->routeIs('reports.balance-sheet', 'reports.equity.*')) $moduleActive = 'balance';
        elseif (request()->routeIs('reports.periods*')) $moduleActive = 'periods';
        elseif (request()->routeIs('ledger.*')) $moduleActive = 'ledger';
        elseif (request()->routeIs('journals.*')) $moduleActive = 'journals';
        elseif (request()->routeIs('accounts.*')) $moduleActive = 'accounts';
        elseif (request()->routeIs('reports.cash-flow')) $moduleActive = 'cashflow';
        elseif (request()->routeIs('reports.ppn*')) $moduleActive = 'vat';
        else $moduleActive = 'profit';
    } elseif (request()->routeIs('recipes.*', 'catalog.settings.*')) {
        $moduleKey = 'catalog'; $moduleLabel = 'Menu & katalog';
        $moduleActive = request()->routeIs('catalog.settings.*') ? 'store' : 'recipes';
    } elseif (request()->routeIs('settings.*', 'staff.*', 'outlets.*', 'payment-gateway.*', 'audit-logs.*', 'data-transfer.*', 'support.*', 'features.*', 'platform.*')) {
        $moduleKey = 'settings'; $moduleLabel = 'Pengaturan & bantuan';
        if (request()->routeIs('settings.*')) $moduleActive = 'business';
        elseif (request()->routeIs('staff.*')) $moduleActive = 'team';
        elseif (request()->routeIs('outlets.*')) $moduleActive = 'outlets';
        elseif (request()->routeIs('payment-gateway.*')) $moduleActive = 'payments';
        elseif (request()->routeIs('audit-logs.*')) $moduleActive = 'audit';
        elseif (request()->routeIs('data-transfer.*')) $moduleActive = 'transfer';
        elseif (request()->routeIs('support.*')) $moduleActive = 'support';
        elseif (request()->routeIs('platform.*')) $moduleActive = 'platform';
        else $moduleActive = 'prd';
    } elseif (request()->routeIs('installments.*') && ! request()->routeIs('installments.contract', 'installments.receipt')) {
        $moduleKey = 'installments'; $moduleLabel = 'Cicilan syariah';
        $moduleActive = request()->routeIs('installments.simulate') ? 'simulation' : (request()->routeIs('installments.settings*') ? 'settings' : 'contracts');
    } elseif (request()->routeIs('employees.*', 'attendance.*', 'payroll.*', 'advances.*') && ! request()->routeIs('payroll.slip')) {
        $moduleKey = 'people'; $moduleLabel = 'Karyawan & payroll';
        $moduleActive = request()->routeIs('employees.*') ? 'employees' : (request()->routeIs('attendance.clock', 'attendance.clock-in', 'attendance.clock-out') ? 'clock' : (request()->routeIs('attendance.requests', 'attendance.decide') ? 'requests' : (request()->routeIs('attendance.recap') ? 'recap' : (request()->routeIs('attendance.settings*') ? 'settings' : (request()->routeIs('payroll.*') ? 'payroll' : (request()->routeIs('advances.*') ? 'advances' : 'attendance'))))));
    } elseif (request()->routeIs('purchasing.*')) {
        $moduleKey = 'purchasing'; $moduleLabel = 'Pembelian';
        $moduleActive = request()->routeIs('purchasing.aging') ? 'aging' : (request()->routeIs('purchasing.suppliers*') ? 'suppliers' : 'orders');
    } elseif (request()->routeIs('inbox.*')) {
        $moduleKey = 'inbox'; $moduleLabel = 'Kotak masuk';
        $moduleActive = request()->routeIs('inbox.settings*') ? 'settings' : 'chats';
    } elseif (request()->routeIs('rentals.*') && ! request()->routeIs('rentals.print')) {
        $moduleKey = 'rentals'; $moduleLabel = 'Sewa alat';
        $moduleActive = request()->routeIs('rentals.items*', 'rentals.units.*') ? 'items' : (request()->routeIs('rentals.report') ? 'report' : 'transactions');
    }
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
    <script defer src="{{ asset('js/offline-register.js') }}"></script>
    @stack('head')
</head>
<body>
    <div class="app-shell">
        <div id="coop-sidebar"></div>
        <main class="main-area">
            <div id="coop-topbar"></div>
            <section class="page-content">
                @if(isset($impersonation))<div class="alert error"><div><b>Mode dukungan:</b> Anda masuk sebagai pemilik toko sampai {{ $impersonation->expires_at }}. Semua aksi tercatat.</div><form method="post" action="{{ route('impersonate.stop') }}">@csrf<button class="btn btn-secondary">Keluar dari mode dukungan</button></form></div>@endif
                @php $__tenantForNotice = request()->attributes->get('tenant'); $__notices = $__tenantForNotice ? \Illuminate\Support\Facades\DB::table('tenant_notices')->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $__tenantForNotice->id))->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->orderByDesc('created_at')->limit(2)->get() : collect(); @endphp
                @foreach($__notices as $__notice)<div class="alert"><div><b>{{ $__notice->title }}</b><br>{{ $__notice->body }}</div></div>@endforeach
                @if(session('success'))<div class="alert success">{{ session('success') }}<button onclick="this.parentElement.remove()">×</button></div>@endif
                @if($errors->any())<div class="alert error"><div><b>Periksa lagi datanya:</b><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div><button onclick="this.parentElement.remove()">×</button></div>@endif
                @if($moduleKey)<div class="module-tabs-wrap">@include('partials.module-tabs', compact('moduleKey', 'moduleLabel', 'moduleActive'))</div>@endif
                @yield('content')
            </section>
        </main>
    </div>
    <script>window.rKasirUi = @json($ui);</script>
    @stack('scripts')
</body>
</html>
