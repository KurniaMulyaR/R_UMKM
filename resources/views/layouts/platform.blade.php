<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Panel master') · R Kasir</title>
    @include('partials.theme-script')
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
</head>
<body>
    <header class="platform-bar">
        <a class="platform-brand" href="{{ route('platform.dashboard') }}">R Kasir <span>Panel master</span></a>
        <nav class="platform-nav">
            @php $can = fn (string $area) => \App\Support\PlatformRoles::allows($platformRole ?? 'super_admin', $area, false); @endphp
            @if($can('analytics'))<a href="{{ route('platform.dashboard') }}" @class(['active' => request()->routeIs('platform.dashboard')])>Ringkasan</a>
            <a href="{{ route('platform.analytics') }}" @class(['active' => request()->routeIs('platform.analytics')])>Analitik</a>
            <a href="{{ route('platform.analytics.regions') }}" @class(['active' => request()->routeIs('platform.analytics.regions')])>Wilayah</a>
            <a href="{{ route('platform.analytics.usage') }}" @class(['active' => request()->routeIs('platform.analytics.usage')])>Pemakaian</a>@endif
            @if($can('health'))<a href="{{ route('platform.health') }}" @class(['active' => request()->routeIs('platform.health')])>Kesehatan</a>
            <a href="{{ route('platform.health.integrations') }}" @class(['active' => request()->routeIs('platform.health.integrations')])>Integrasi</a>
            <a href="{{ route('platform.health.alerts') }}" @class(['active' => request()->routeIs('platform.health.alerts')])>Peringatan</a>@endif
            @if($can('tenants'))<a href="{{ route('platform.tenants') }}" @class(['active' => request()->routeIs('platform.tenants*')])>Usaha</a>@endif
            @if($can('tickets'))<a href="{{ route('platform.tickets.index') }}" @class(['active' => request()->routeIs('platform.tickets.*')])>Tiket</a>
            <a href="{{ route('platform.tickets.site-services') }}" @class(['active' => request()->routeIs('platform.tickets.site-services*')])>Layanan situs</a>
            <a href="{{ route('platform.tickets.abuse') }}" @class(['active' => request()->routeIs('platform.tickets.abuse*')])>Laporan abuse</a>@endif
            @if($can('community'))<a href="{{ route('platform.community') }}" @class(['active' => request()->routeIs('platform.community*')])>Komunitas</a>@endif
            @if($can('privacy'))<a href="{{ route('platform.privacy') }}" @class(['active' => request()->routeIs('platform.privacy*')])>Data pribadi</a>@endif
            @if($can('spotlight'))<a href="{{ route('platform.spotlight') }}" @class(['active' => request()->routeIs('platform.spotlight*')])>Sorotan</a>@endif
            @if($can('logs'))<a href="{{ route('platform.logs') }}" @class(['active' => request()->routeIs('platform.logs')])>Log audit</a>
            <a href="{{ route('platform.activity') }}" @class(['active' => request()->routeIs('platform.activity')])>Aktivitas</a>@endif
            @if($can('plans'))<a href="{{ route('platform.payroll.index') }}" @class(['active' => request()->routeIs('platform.payroll*')])>Pajak &amp; BPJS</a>@endif
            @if($can('security'))<a href="{{ route('platform.security') }}" @class(['active' => request()->routeIs('platform.security')])>Keamanan</a>
            <a href="{{ route('platform.security.audit') }}" @class(['active' => request()->routeIs('platform.security.audit')])>Rantai audit</a>@endif
            @if($can('staff'))<a href="{{ route('platform.staff') }}" @class(['active' => request()->routeIs('platform.staff*')])>Tim</a>@endif
        </nav>
        <form method="post" action="{{ route('logout') }}">@csrf<button class="btn btn-secondary" type="submit">Keluar</button></form>
    </header>
    <main class="platform-main">
        @if(session('success'))<div class="alert success">{{ session('success') }}<button onclick="this.parentElement.remove()">×</button></div>@endif
        @if($errors->any())<div class="alert error"><div><b>Periksa lagi datanya:</b><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div><button onclick="this.parentElement.remove()">×</button></div>@endif
        @yield('content')
    </main>
</body>
</html>
