@extends('layouts.app')
@section('title', 'Kasir')
@section('crumb', 'Kasir')
@section('content')
@php
    $posBootstrap = [
        'catalog' => $catalog,
        'customers' => $customers,
        'checkoutUrl' => route('pos.checkout'),
        'csrfToken' => csrf_token(),
        'offlineSessionUrl' => route('pos.offline-session'),
        'userId' => auth()->id(),
        'tenantId' => $tenant->id ?? request()->attributes->get('tenant')->id,
        'taxSettings' => $taxSettings,
        'shiftOpen' => (bool) $shift,
        'shiftOpenedAt' => $shift ? \Illuminate\Support\Carbon::parse($shift->opened_at)->format('H:i') : '',
        'productsUrl' => route('products.index'),
        'shiftOpenUrl' => route('shifts.open'),
        'shiftCloseUrl' => route('shifts.close'),
        'xenditEnabled' => (bool) $xenditEnabled,
        'qrisUrl' => route('pos.qris.store'),
        'promoPreviewUrl' => route('pos.promo-preview'),
        'loyaltyPreviewUrl' => route('pos.loyalty-preview'),
        'customerPricesUrl' => route('pos.customer-prices'),
        'discountApproval' => $discountApproval,
        'initialCustomerId' => $initialCustomerId,
        'initialNotes' => $initialNotes,
        'relatedSaleNumber' => $relatedSale?->sale_number,
    ];
@endphp
@foreach($paidCharges as $charge)
<div class="alert success" style="display:flex;justify-content:space-between;align-items:center;gap:12px">
    <span>Pembayaran QRIS Rp {{ number_format($charge->amount, 0, ',', '.') }} sudah masuk tetapi transaksinya belum diselesaikan.</span>
    <form method="post" action="{{ route('pos.qris.complete', $charge->id) }}">@csrf<button class="btn btn-primary">Selesaikan transaksi</button></form>
</div>
@endforeach
@if($errors->any())<div class="alert error">{{ $errors->first() }}</div>@endif
<div id="pos-app" aria-live="polite"></div>
<script id="pos-bootstrap" type="application/json">@json($posBootstrap)</script>
<noscript>Halaman kasir membutuhkan JavaScript aktif untuk mengelola keranjang.</noscript>
@endsection
