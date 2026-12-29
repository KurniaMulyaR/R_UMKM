<?php

use App\Http\Controllers\AssetController;
use App\Http\Controllers\AiAssistantController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\ExpenseDraftController;
use App\Http\Controllers\RestockController;
use App\Http\Controllers\PlatformController;
use App\Http\Controllers\SerialController;
use App\Http\Controllers\PromoController;
use App\Http\Controllers\PublicCatalogController;
use App\Http\Controllers\CatalogSettingsController;
use App\Http\Controllers\PlatformTicketController;
use App\Http\Controllers\SupportTicketController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\RecipeController;
use App\Http\Controllers\VatReportController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\SetupController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\FeatureHubController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\InstallmentController;
use App\Http\Controllers\QuotationController;
use App\Http\Controllers\RentalController;
use App\Http\Controllers\RentalItemController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\PurchaseReturnController;
use App\Http\Controllers\PurchaseScanController;
use App\Http\Controllers\PurchasingController;
use App\Http\Controllers\AccountingPeriodController;
use App\Http\Controllers\ChartOfAccountsController;
use App\Http\Controllers\JournalController;
use App\Http\Controllers\LedgerController;
use App\Http\Controllers\ReconciliationController;
use App\Http\Controllers\PaymentGatewayController;
use App\Http\Controllers\QrisChargeController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SaleReturnController;
use App\Http\Controllers\XenditWebhookController;
use App\Http\Controllers\WhatsAppWebhookController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\MetaWebhookController;
use App\Http\Controllers\StockCountController;
use App\Http\Controllers\TenantSettingsController;
use App\Http\Controllers\AccessMatrixController;
use App\Http\Controllers\ProductVariantController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\CashFlowController;
use App\Http\Controllers\StockTransferController;
use App\Http\Controllers\OutletController;
use App\Http\Controllers\SalesController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\ShiftController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    if (auth()->check()) return redirect()->route('dashboard');
    return DB::table('users')->count() === 0 ? redirect()->route('setup') : redirect()->route('login');
})->name('home');

Route::middleware('throttle:60,1')->prefix('toko')->name('catalog.')->group(function () {
    Route::get('/{slug}', [PublicCatalogController::class, 'show'])->name('public');
    Route::get('/{slug}/produk/{productId}', [PublicCatalogController::class, 'product'])->name('product');
    Route::get('/{slug}/sitemap.xml', [PublicCatalogController::class, 'sitemap'])->name('sitemap');
    Route::get('/{slug}/robots.txt', [PublicCatalogController::class, 'robots'])->name('robots');
    Route::get('/{slug}/aset/{kind}', [PublicCatalogController::class, 'asset'])->name('asset');
    Route::post('/{slug}/pesan', [PublicCatalogController::class, 'order'])->middleware('throttle:10,60')->name('order');
    Route::post('/{slug}/lapor', [PublicCatalogController::class, 'report'])->middleware('throttle:5,60')->name('report');
    Route::post('/{slug}/klik', [PublicCatalogController::class, 'click'])->middleware('throttle:60,1')->name('click');
});

Route::get('/internal/domain-allowed', [\App\Http\Controllers\SiteSettingsController::class, 'domainAllowed'])->middleware('throttle:120,1')->name('internal.domain-allowed');

Route::get('/setup', [SetupController::class, 'create'])->name('setup');
Route::post('/setup', [SetupController::class, 'store'])->middleware(['guest', 'throttle:5,1'])->name('setup.store');

Route::middleware('throttle:60,1')->prefix('portal')->name('portal.')->group(function () {
    Route::get('/{token}', [\App\Http\Controllers\PortalController::class, 'show'])->name('show');
    Route::post('/{token}/qris', [\App\Http\Controllers\PortalController::class, 'charge'])->middleware('throttle:10,1')->name('charge');
    Route::get('/{token}/qris/{chargeId}', [\App\Http\Controllers\PortalController::class, 'status'])->middleware('throttle:60,1')->name('charge.status');
});

Route::post('/webhooks/xendit/{tenantId}', XenditWebhookController::class)->middleware('throttle:120,1')->name('webhooks.xendit');
Route::get('/webhooks/whatsapp/{tenantId}', [WhatsAppWebhookController::class, 'verify'])->middleware('throttle:60,1')->name('webhooks.whatsapp.verify');
Route::post('/webhooks/whatsapp/{tenantId}', [WhatsAppWebhookController::class, 'receive'])->middleware('throttle:300,1')->name('webhooks.whatsapp');
Route::get('/webhooks/meta/{tenantId}', [MetaWebhookController::class, 'verify'])->middleware('throttle:60,1')->name('webhooks.meta.verify');
Route::post('/webhooks/meta/{tenantId}', [MetaWebhookController::class, 'receive'])->middleware('throttle:300,1')->name('webhooks.meta');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:8,1')->name('login.store');
});
Route::post('/logout', [LoginController::class, 'destroy'])->middleware('auth')->name('logout');

Route::get('/toko-pilihan', [\App\Http\Controllers\SpotlightController::class, 'publicPage'])->middleware('throttle:60,1')->name('spotlight.public');

Route::middleware(['auth', 'platform'])->prefix('platform/2fa')->name('platform.2fa.')->group(function () {
    $tf = \App\Http\Controllers\PlatformTwoFactorController::class;
    Route::get('/setup', [$tf, 'setup'])->name('setup');
    Route::post('/setup', [$tf, 'confirm'])->middleware('throttle:10,1')->name('confirm');
    Route::get('/challenge', [$tf, 'challenge'])->name('challenge');
    Route::post('/challenge', [$tf, 'verify'])->middleware('throttle:6,1')->name('verify');
});

Route::middleware(['auth', 'platform', 'platform.2fa', 'platform.access'])->prefix('platform')->name('platform.')->group(function () {
    $ctl = \App\Http\Controllers\PlatformControlController::class;
    Route::get('/analytics', [$ctl, 'analytics'])->name('analytics');
    Route::get('/health', [$ctl, 'health'])->name('health');
    Route::get('/security', [$ctl, 'security'])->name('security');
    Route::get('/activity', [$ctl, 'activity'])->name('activity');
    Route::get('/staff', [$ctl, 'staff'])->name('staff');
    Route::patch('/staff/{id}/role', [$ctl, 'setRole'])->name('staff.role');
    Route::post('/staff/{id}/reset-2fa', [$ctl, 'resetTwoFactor'])->name('staff.reset2fa');
    Route::put('/tenants/{tenantId}/flags', [$ctl, 'updateFlags'])->name('flags.update');
    Route::post('/notices', [$ctl, 'storeNotice'])->name('notices.store');
    $payrollParams = \App\Http\Controllers\PlatformPayrollParameterController::class;
    Route::get('/payroll-parameters', [$payrollParams, 'index'])->name('payroll.index');
    Route::put('/payroll-parameters/{key}', [$payrollParams, 'update'])->name('payroll.update');
    Route::delete('/payroll-parameters/{key}', [$payrollParams, 'reset'])->name('payroll.reset');
    $spot = \App\Http\Controllers\PlatformSpotlightController::class;
    Route::get('/spotlight', [$spot, 'index'])->name('spotlight');
    Route::post('/spotlight/run', [$spot, 'run'])->name('spotlight.run');
    Route::post('/spotlight/assessments/{id}/review', [$spot, 'review'])->name('spotlight.review');
    Route::post('/spotlight/objections/{id}', [$spot, 'objection'])->name('spotlight.objection');
    Route::post('/spotlight/campaigns', [$spot, 'storeCampaign'])->name('spotlight.campaigns.store');
    Route::get('/spotlight/campaigns/{id}', [$spot, 'campaign'])->name('spotlight.campaign');
    Route::post('/spotlight/campaigns/{id}/publish', [$spot, 'publish'])->name('spotlight.campaigns.publish');
    Route::post('/spotlight/campaigns/{id}/close', [$spot, 'close'])->name('spotlight.campaigns.close');
    $community = \App\Http\Controllers\PlatformCommunityController::class;
    Route::get('/community', [$community, 'index'])->name('community');
    Route::post('/community/reports/{id}', [$community, 'handleReport'])->name('community.report');
    Route::patch('/community/posts/{id}', [$community, 'updatePost'])->name('community.post');
    Route::post('/community/posts/{id}/official-reply', [$community, 'officialReply'])->name('community.reply');
    Route::post('/community/announcements', [$community, 'storeAnnouncement'])->name('community.announcements.store');
    Route::patch('/community/announcements/{id}', [$community, 'updateAnnouncement'])->name('community.announcements.update');
    Route::get('/', [PlatformController::class, 'dashboard'])->name('dashboard');
    Route::get('/tenants', [PlatformController::class, 'tenants'])->name('tenants');
    Route::get('/tenants/{tenantId}', [PlatformController::class, 'show'])->name('tenants.show');
    Route::post('/tenants/{tenantId}/plan', [PlatformController::class, 'updatePlan'])->name('tenants.plan');
    Route::post('/tenants/{tenantId}/suspend', [PlatformController::class, 'suspend'])->name('tenants.suspend');
    Route::post('/tenants/{tenantId}/activate', [PlatformController::class, 'activate'])->name('tenants.activate');
    Route::get('/logs', [PlatformController::class, 'logs'])->name('logs');
    Route::get('/tickets', [PlatformTicketController::class, 'index'])->name('tickets.index');
    Route::get('/tickets/{ticketId}', [PlatformTicketController::class, 'show'])->name('tickets.show');
    Route::post('/tickets/{ticketId}/reply', [PlatformTicketController::class, 'reply'])->name('tickets.reply');
    Route::post('/tickets/{ticketId}/status', [PlatformTicketController::class, 'setStatus'])->name('tickets.status');
    Route::get('/layanan-situs', [\App\Http\Controllers\PlatformSiteServiceController::class, 'index'])->name('tickets.site-services');
    Route::get('/laporan-abuse', [\App\Http\Controllers\PlatformSiteServiceController::class, 'abuse'])->name('tickets.abuse');
    Route::post('/laporan-abuse/{id}', [\App\Http\Controllers\PlatformSiteServiceController::class, 'abuseUpdate'])->name('tickets.abuse.update');
    Route::get('/layanan-situs/{id}', [\App\Http\Controllers\PlatformSiteServiceController::class, 'show'])->name('tickets.site-services.show');
    Route::post('/layanan-situs/{id}', [\App\Http\Controllers\PlatformSiteServiceController::class, 'update'])->name('tickets.site-services.update');
});

Route::middleware(['auth', 'tenant'])->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::get('/features', FeatureHubController::class)->name('features.index');
    Route::get('/pos', [PosController::class, 'index'])->name('pos.index');
    Route::post('/pos/checkout', [PosController::class, 'checkout'])->middleware('throttle:30,1')->name('pos.checkout');
    Route::post('/pos/loyalty-preview', [\App\Http\Controllers\LoyaltyController::class, 'preview'])->middleware('throttle:240,1')->name('pos.loyalty-preview');
    Route::get('/pos/offline-session', [PosController::class, 'offlineSession'])->middleware('throttle:60,1')->name('pos.offline-session');
    Route::get('/pos/customer-prices', [PosController::class, 'customerPrices'])->middleware('throttle:240,1')->name('pos.customer-prices');
    Route::post('/pos/promo-preview', [PosController::class, 'promoPreview'])->middleware('throttle:240,1')->name('pos.promo-preview');
    Route::post('/pos/qris', [QrisChargeController::class, 'store'])->middleware('throttle:20,1')->name('pos.qris.store');
    Route::get('/pos/qris/{id}/status', [QrisChargeController::class, 'status'])->middleware('throttle:120,1')->name('pos.qris.status');
    Route::post('/pos/qris/{id}/complete', [QrisChargeController::class, 'complete'])->middleware('throttle:30,1')->name('pos.qris.complete');
    Route::post('/pos/qris/{id}/cancel', [QrisChargeController::class, 'cancel'])->name('pos.qris.cancel');
    Route::get('/payment-gateway', [PaymentGatewayController::class, 'edit'])->middleware('role:owner')->name('payment-gateway.edit');
    Route::put('/payment-gateway', [PaymentGatewayController::class, 'update'])->middleware('role:owner')->name('payment-gateway.update');
    Route::get('/products', [ProductController::class, 'index'])->name('products.index');
    Route::post('/products/categories', [ProductController::class, 'storeCategory'])->middleware('role:owner,manager,warehouse')->name('products.categories.store');
    Route::post('/products', [ProductController::class, 'store'])->middleware('role:owner,manager,warehouse')->name('products.store');
    Route::get('/products/{id}', [ProductController::class, 'show'])->name('products.show');
    Route::patch('/products/{id}/status', [ProductController::class, 'toggleStatus'])->middleware('role:owner,manager')->name('products.status');
    Route::delete('/products/{id}', [ProductController::class, 'destroy'])->middleware('role:owner')->name('products.destroy');
    Route::get('/products/{id}/edit', [ProductController::class, 'edit'])->middleware('role:owner,manager')->name('products.edit');
    Route::middleware('role:owner,manager')->prefix('products/{id}')->name('products.')->group(function () {
        Route::get('/variants', [ProductVariantController::class, 'index'])->name('variants');
        Route::post('/variants', [ProductVariantController::class, 'storeVariant'])->name('variants.store');
        Route::post('/variants/{variantId}/archive', [ProductVariantController::class, 'archiveVariant'])->name('variants.archive');
        Route::post('/units', [ProductVariantController::class, 'storeUnit'])->name('units.store');
        Route::put('/units/{unitId}/prices', [ProductVariantController::class, 'updateUnitPrices'])->name('units.prices');
        Route::delete('/units/{unitId}', [ProductVariantController::class, 'destroyUnit'])->name('units.destroy');
    });
    Route::put('/products/{id}', [ProductController::class, 'update'])->middleware('role:owner,manager')->name('products.update');
    Route::post('/products/{id}/archive', [ProductController::class, 'archive'])->middleware('role:owner,manager')->name('products.archive');
    Route::post('/products/{id}/restore', [ProductController::class, 'restore'])->middleware('role:owner,manager')->name('products.restore');
    Route::get('/staff', [StaffController::class, 'index'])->middleware('role:owner,manager')->name('staff.index');
    Route::post('/staff', [StaffController::class, 'store'])->middleware('role:owner')->name('staff.store');
    Route::put('/staff/{userId}', [StaffController::class, 'update'])->middleware('role:owner')->name('staff.update');
    Route::post('/staff/{userId}/password', [StaffController::class, 'resetPassword'])->middleware('role:owner')->name('staff.password');
    Route::post('/staff/{userId}/status/{status}', [StaffController::class, 'setStatus'])->middleware('role:owner')->name('staff.status');
    Route::get('/access', [AccessMatrixController::class, 'index'])->middleware('role:owner,manager')->name('access.matrix');
    Route::get('/settings', [TenantSettingsController::class, 'edit'])->middleware('role:owner')->name('settings.edit');
    Route::put('/settings', [TenantSettingsController::class, 'update'])->middleware('role:owner')->name('settings.update');
    Route::get('/settings/starter-pack', [\App\Http\Controllers\StarterPackController::class, 'index'])->middleware('role:owner')->name('settings.starter-pack');
    Route::post('/settings/starter-pack', [\App\Http\Controllers\StarterPackController::class, 'apply'])->middleware('role:owner')->name('settings.starter-pack.apply');
    Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
    Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
    Route::put('/customers/{id}', [CustomerController::class, 'update'])->middleware('role:owner,manager')->name('customers.update');
    Route::get('/customers/aging', [CustomerController::class, 'aging'])->middleware('role:owner,manager')->name('customers.aging');
    Route::get('/shifts', [ShiftController::class, 'index'])->name('shifts.index');
    Route::post('/shifts/open', [ShiftController::class, 'open'])->name('shifts.open');
    Route::post('/shifts/close', [ShiftController::class, 'close'])->name('shifts.close');
    Route::get('/sales', [SalesController::class, 'index'])->name('sales.index');
    Route::get('/sales/{id}', [SalesController::class, 'show'])->name('sales.show');
    Route::post('/sales/{id}/portal-link', [\App\Http\Controllers\PortalLinkController::class, 'store'])->middleware('role:owner,manager,cashier')->name('sales.portal-link.store');
    Route::delete('/sales/{id}/portal-link', [\App\Http\Controllers\PortalLinkController::class, 'revoke'])->middleware('role:owner,manager')->name('sales.portal-link.revoke');
    Route::prefix('social')->name('social.')->middleware('role:owner,manager')->group(function () {
        $c = \App\Http\Controllers\SocialPostController::class;
        Route::get('/', [$c, 'index'])->name('index');
        Route::get('/create', [$c, 'create'])->name('create');
        Route::post('/compose', [$c, 'compose'])->middleware('throttle:30,1')->name('compose');
        Route::post('/', [$c, 'store'])->name('store');
        Route::get('/{id}', [$c, 'show'])->name('show');
        Route::get('/{id}/media', [$c, 'media'])->name('media');
        Route::patch('/{id}/targets/{platform}', [$c, 'markTarget'])->name('target');
        Route::patch('/{id}/targets/{platform}/metrics', [$c, 'updateMetrics'])->name('metrics');
        Route::delete('/{id}', [$c, 'destroy'])->name('destroy');
    });
    Route::prefix('ads')->name('ads.')->middleware('role:owner,manager')->group(function () {
        $c = \App\Http\Controllers\AdCampaignController::class;
        Route::get('/', [$c, 'index'])->name('index');
        Route::get('/create', [$c, 'create'])->name('create');
        Route::post('/', [$c, 'store'])->name('store');
        Route::get('/{id}', [$c, 'show'])->name('show');
        Route::patch('/{id}/status', [$c, 'updateStatus'])->name('status');
        Route::post('/{id}/spend', [$c, 'storeSpend'])->name('spend.store');
        Route::post('/{id}/spend/import', [$c, 'importSpend'])->middleware('throttle:10,1')->name('spend.import');
        Route::delete('/{id}', [$c, 'destroy'])->name('destroy');
    });
    Route::prefix('marketplace')->name('marketplace.')->middleware('role:owner,manager')->group(function () {
        $c = \App\Http\Controllers\MarketplaceController::class;
        Route::get('/', [$c, 'index'])->name('index');
        Route::post('/', [$c, 'store'])->name('store');
        Route::get('/{id}', [$c, 'show'])->name('show');
        Route::put('/{id}', [$c, 'update'])->name('update');
        Route::post('/{id}/auto-map', [$c, 'autoMap'])->name('auto-map');
        Route::post('/{id}/listings', [$c, 'storeListing'])->name('listings.store');
        Route::delete('/{id}/listings/{listingId}', [$c, 'destroyListing'])->name('listings.destroy');
        Route::post('/{id}/export', [$c, 'export'])->name('export');
        Route::post('/{id}/orders/import', [$c, 'importOrders'])->middleware('throttle:10,1')->name('orders.import');
        Route::post('/{id}/orders/{orderId}/settle', [$c, 'settle'])->name('orders.settle');
    });
    Route::get('/settings/api-tokens', [\App\Http\Controllers\ApiTokenController::class, 'index'])->middleware('role:owner')->name('api-tokens.index');
    Route::post('/settings/api-tokens', [\App\Http\Controllers\ApiTokenController::class, 'store'])->middleware('role:owner')->name('api-tokens.store');
    Route::delete('/settings/api-tokens/{id}', [\App\Http\Controllers\ApiTokenController::class, 'revoke'])->middleware('role:owner')->name('api-tokens.revoke');
    Route::get('/sales/{id}/payments/{paymentId}/proof', [SalesController::class, 'paymentProof'])->name('sales.payment-proof');
    Route::get('/sales/{id}/return', [SaleReturnController::class, 'create'])->middleware('role:owner,manager')->name('sales.return.create');
    Route::post('/sales/{id}/return', [SaleReturnController::class, 'store'])->middleware('role:owner,manager')->name('sales.return.store');
    Route::get('/sales/{id}/invoice', [DocumentController::class, 'invoice'])->name('documents.invoice');
    Route::get('/sales/{id}/delivery-note', [DocumentController::class, 'deliveryNote'])->name('documents.delivery-note');
    Route::get('/sales/{id}/struk', [DocumentController::class, 'thermal'])->name('documents.thermal');
    Route::get('/sales/{id}/receipts/{paymentId}', [DocumentController::class, 'receipt'])->name('documents.receipt');
    Route::get('/sales/{id}/returns/{returnId}/note', [DocumentController::class, 'saleReturn'])->middleware('role:owner,manager')->name('documents.sale-return');
    Route::get('/purchasing/returns/{returnId}/note', [DocumentController::class, 'purchaseReturn'])->middleware('role:owner,manager')->name('documents.purchase-return');
    Route::middleware('role:owner,manager')->prefix('quotations')->name('quotations.')->group(function () {
        Route::get('/', [QuotationController::class, 'index'])->name('index');
        Route::get('/create', [QuotationController::class, 'create'])->name('create');
        Route::post('/', [QuotationController::class, 'store'])->name('store');
        Route::get('/{id}', [QuotationController::class, 'show'])->name('show');
        Route::get('/{id}/edit', [QuotationController::class, 'edit'])->name('edit');
        Route::put('/{id}', [QuotationController::class, 'update'])->name('update');
        Route::get('/{id}/print', [QuotationController::class, 'print'])->name('print');
        Route::post('/{id}/status', [QuotationController::class, 'transition'])->name('transition');
        Route::post('/{id}/extend', [QuotationController::class, 'extend'])->name('extend');
        Route::post('/{id}/convert', [QuotationController::class, 'convert'])->name('convert');
    });
    Route::middleware('role:owner,manager')->prefix('installments')->name('installments.')->group(function () {
        Route::get('/', [InstallmentController::class, 'index'])->name('index');
        Route::get('/settings', [InstallmentController::class, 'settings'])->name('settings');
        Route::put('/settings', [InstallmentController::class, 'saveSettings'])->name('settings.save');
        Route::get('/simulate', [InstallmentController::class, 'simulate'])->name('simulate');
        Route::get('/create', [InstallmentController::class, 'create'])->name('create');
        Route::post('/', [InstallmentController::class, 'store'])->name('store');
        Route::get('/{id}', [InstallmentController::class, 'show'])->name('show');
        Route::get('/{id}/contract', [InstallmentController::class, 'printContract'])->name('contract');
        Route::get('/{id}/receipts/{paymentId}', [InstallmentController::class, 'printReceipt'])->name('receipt');
        Route::post('/{id}/approve', [InstallmentController::class, 'approve'])->name('approve');
        Route::post('/{id}/reject', [InstallmentController::class, 'reject'])->name('reject');
        Route::post('/{id}/activate', [InstallmentController::class, 'activate'])->name('activate');
        Route::post('/{id}/pay', [InstallmentController::class, 'pay'])->name('pay');
        Route::post('/{id}/schedules/{scheduleId}/late', [InstallmentController::class, 'markLate'])->name('late');
        Route::post('/{id}/restructure', [InstallmentController::class, 'restructure'])->name('restructure');
        Route::post('/{id}/settle', [InstallmentController::class, 'settle'])->name('settle');
        Route::post('/{id}/communications', [InstallmentController::class, 'logCommunication'])->name('communications');
        Route::post('/{id}/schedules/{scheduleId}/remind', [InstallmentController::class, 'remind'])->name('remind');
        Route::post('/{id}/schedules/{scheduleId}/remind-whatsapp', [InstallmentController::class, 'remindWhatsapp'])->middleware('throttle:30,1')->name('remind-whatsapp');
    });
    Route::middleware('role:owner,manager')->prefix('rentals')->name('rentals.')->group(function () {
        Route::get('/', [RentalController::class, 'index'])->name('index');
        Route::get('/create', [RentalController::class, 'create'])->name('create');
        Route::post('/', [RentalController::class, 'store'])->name('store');
        Route::get('/report', [RentalController::class, 'report'])->name('report');
        Route::get('/items', [RentalItemController::class, 'index'])->name('items');
        Route::post('/items', [RentalItemController::class, 'store'])->name('items.store');
        Route::put('/items/{id}', [RentalItemController::class, 'update'])->name('items.update');
        Route::post('/items/{id}/units', [RentalItemController::class, 'storeUnit'])->name('units.store');
        Route::patch('/units/{id}/status', [RentalItemController::class, 'setUnitStatus'])->name('units.status');
        Route::patch('/units/{id}/asset', [RentalItemController::class, 'linkAsset'])->name('units.asset');
        Route::get('/{id}', [RentalController::class, 'show'])->name('show');
        Route::get('/{id}/print', [RentalController::class, 'print'])->name('print');
        Route::post('/{id}/remind', [RentalController::class, 'remind'])->middleware('throttle:30,1')->name('remind');
        Route::post('/{id}/pickup', [RentalController::class, 'pickup'])->name('pickup');
        Route::post('/{id}/extend', [RentalController::class, 'extend'])->name('extend');
        Route::post('/{id}/cancel', [RentalController::class, 'cancel'])->name('cancel');
        Route::post('/{id}/complete', [RentalController::class, 'complete'])->name('complete');
    });
    Route::post('/sales/{id}/payments', [SalesController::class, 'collectPayment'])->name('sales.payments.store');
    Route::put('/sales/{id}', [SalesController::class, 'replace'])->middleware('role:owner,manager')->name('sales.replace');
    Route::post('/sales/{id}/void', [SalesController::class, 'void'])->middleware('role:owner')->name('sales.void');

    Route::middleware('role:owner,manager,warehouse')->prefix('purchasing')->name('purchasing.')->group(function () {
        Route::get('/suppliers', [PurchasingController::class, 'suppliers'])->name('suppliers');
        Route::post('/suppliers', [PurchasingController::class, 'storeSupplier'])->name('suppliers.store');
        Route::put('/suppliers/{id}', [PurchasingController::class, 'updateSupplier'])->name('suppliers.update');
        Route::patch('/suppliers/{id}/status', [PurchasingController::class, 'toggleSupplierStatus'])->name('suppliers.status');
        Route::delete('/suppliers/{id}', [PurchasingController::class, 'deleteSupplier'])->name('suppliers.destroy');
        Route::post('/suppliers/{id}/restore', [PurchasingController::class, 'restoreSupplier'])->name('suppliers.restore');
        Route::get('/orders', [PurchasingController::class, 'index'])->name('index');
        Route::get('/orders/create', [PurchasingController::class, 'create'])->name('create');
        Route::post('/orders', [PurchasingController::class, 'store'])->name('store');
        Route::get('/orders/{id}', [PurchasingController::class, 'show'])->name('show');
        Route::post('/orders/{id}/receive', [PurchasingController::class, 'receive'])->name('receive');
    });
    Route::prefix('stock-counts')->name('stock-counts.')->group(function () {
        Route::get('/', [StockCountController::class, 'index'])->middleware('role:owner,manager,warehouse')->name('index');
        Route::get('/create', [StockCountController::class, 'create'])->middleware('role:owner,manager,warehouse')->name('create');
        Route::post('/', [StockCountController::class, 'store'])->middleware('role:owner,manager,warehouse')->name('store');
        Route::get('/{id}', [StockCountController::class, 'show'])->middleware('role:owner,manager,warehouse')->name('show');
        Route::post('/{id}/approve', [StockCountController::class, 'approve'])->middleware('role:owner,manager')->name('approve');
        Route::post('/{id}/reject', [StockCountController::class, 'reject'])->middleware('role:owner,manager')->name('reject');
    });
    Route::prefix('stock-transfers')->name('stock-transfers.')->middleware('role:owner,manager,warehouse')->group(function () {
        Route::get('/', [StockTransferController::class, 'index'])->name('index');
        Route::get('/create', [StockTransferController::class, 'create'])->name('create');
        Route::post('/', [StockTransferController::class, 'store'])->name('store');
        Route::get('/{id}', [StockTransferController::class, 'show'])->name('show');
        Route::post('/{id}/receive', [StockTransferController::class, 'receive'])->name('receive');
        Route::post('/{id}/cancel', [StockTransferController::class, 'cancel'])->name('cancel');
    });
    Route::prefix('outlets')->name('outlets.')->group(function () {
        Route::get('/', [OutletController::class, 'index'])->name('index');
        Route::post('/switch/{id}', [OutletController::class, 'switch'])->name('switch');
        Route::middleware('role:owner')->group(function () {
            Route::post('/', [OutletController::class, 'store'])->name('store');
            Route::post('/grant', [OutletController::class, 'grant'])->name('grant');
            Route::post('/revoke', [OutletController::class, 'revoke'])->name('revoke');
        });
    });
    Route::middleware('role:owner,manager')->prefix('reconciliations')->name('reconciliations.')->group(function () {
        Route::get('/', [ReconciliationController::class, 'index'])->name('index');
        Route::post('/', [ReconciliationController::class, 'store'])->name('store');
        Route::get('/{id}', [ReconciliationController::class, 'show'])->name('show');
        Route::put('/{id}', [ReconciliationController::class, 'update'])->name('update');
        Route::delete('/{id}', [ReconciliationController::class, 'destroy'])->name('destroy');
    });
    Route::get('/ledger', [LedgerController::class, 'index'])->middleware('role:owner,manager')->name('ledger.index');
    Route::get('/accounts', [ChartOfAccountsController::class, 'index'])->middleware('role:owner,manager')->name('accounts.index');
    Route::post('/accounts', [ChartOfAccountsController::class, 'store'])->middleware('role:owner')->name('accounts.store');
    Route::prefix('journals')->name('journals.')->group(function () {
        Route::get('/', [JournalController::class, 'index'])->middleware('role:owner,manager')->name('index');
        Route::get('/create', [JournalController::class, 'create'])->middleware('role:owner')->name('create');
        Route::post('/', [JournalController::class, 'store'])->middleware('role:owner')->name('store');
        Route::get('/import', [JournalController::class, 'importForm'])->middleware('role:owner')->name('import');
        Route::get('/import/template', [JournalController::class, 'template'])->middleware('role:owner')->name('template');
        Route::post('/import', [JournalController::class, 'import'])->middleware('role:owner')->name('import.store');
        Route::get('/{id}', [JournalController::class, 'show'])->middleware('role:owner,manager')->name('show');
    });
    Route::get('/reports/balance-sheet', [ReportController::class, 'balanceSheet'])->middleware('role:owner,manager')->name('reports.balance-sheet');
    Route::post('/reports/equity', [ReportController::class, 'storeEquity'])->middleware('role:owner')->name('reports.equity.store');
    Route::get('/reports/periods', [AccountingPeriodController::class, 'index'])->middleware('role:owner,manager')->name('reports.periods');
    Route::post('/reports/periods/close', [AccountingPeriodController::class, 'close'])->middleware('role:owner')->name('reports.periods.close');
    Route::post('/reports/periods/reopen', [AccountingPeriodController::class, 'reopen'])->middleware('role:owner')->name('reports.periods.reopen');
    Route::get('/reports/ppn', [VatReportController::class, 'index'])->middleware('role:owner,manager')->name('reports.ppn');
    Route::post('/reports/ppn/pay', [VatReportController::class, 'pay'])->middleware('role:owner')->name('reports.ppn.pay');
    Route::get('/reports/cash-flow', [CashFlowController::class, 'index'])->middleware('role:owner,manager')->name('reports.cash-flow');
    Route::get('/serials', [SerialController::class, 'index'])->name('serials.index');
    Route::middleware('role:owner,manager')->group(function () {
        Route::post('/serial-cards', [SerialController::class, 'storeCard'])->name('serial-cards.store');
        Route::put('/serial-cards/{cardId}', [SerialController::class, 'updateCard'])->name('serial-cards.update');
        Route::patch('/serial-cards/{cardId}/status', [SerialController::class, 'setCardStatus'])->name('serial-cards.status');
    });
    Route::get('/serials/{serialId}', [SerialController::class, 'show'])->name('serials.show');
    Route::middleware('role:owner,manager')->group(function () {
        Route::post('/serials', [SerialController::class, 'store'])->name('serials.store');
        Route::post('/serials/products/{productId}', [SerialController::class, 'updateProduct'])->name('serials.product');
        Route::post('/serials/{serialId}/status', [SerialController::class, 'setStatus'])->name('serials.status');
        Route::post('/serials/{serialId}/claims', [SerialController::class, 'storeClaim'])->name('serials.claims.store');
        Route::post('/serials/claims/{claimId}', [SerialController::class, 'updateClaim'])->name('serials.claims.update');
    });
    Route::middleware('role:owner,manager')->get('/pricing', [\App\Http\Controllers\PricingController::class, 'index'])->name('pricing.index');
    Route::middleware('role:owner,manager')->prefix('promos')->name('promos.')->group(function () {
        Route::get('/', [PromoController::class, 'index'])->name('index');
        Route::post('/', [PromoController::class, 'store'])->name('store');
        Route::get('/{id}', [PromoController::class, 'edit'])->name('edit');
        Route::put('/{id}', [PromoController::class, 'update'])->name('update');
        Route::post('/{id}/toggle', [PromoController::class, 'toggle'])->name('toggle');
    });
    Route::middleware('role:owner,manager')->prefix('price-groups')->name('price-groups.')->group(function () {
        Route::get('/', [\App\Http\Controllers\PriceGroupController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\PriceGroupController::class, 'store'])->name('store');
        Route::get('/{id}', [\App\Http\Controllers\PriceGroupController::class, 'show'])->name('show');
        Route::put('/{id}', [\App\Http\Controllers\PriceGroupController::class, 'update'])->name('update');
        Route::delete('/{id}', [\App\Http\Controllers\PriceGroupController::class, 'destroy'])->name('destroy');
        Route::post('/{id}/overrides', [\App\Http\Controllers\PriceGroupController::class, 'storeOverride'])->name('overrides.store');
        Route::delete('/{id}/overrides/{priceId}', [\App\Http\Controllers\PriceGroupController::class, 'destroyOverride'])->name('overrides.destroy');
        Route::post('/{id}/members', [\App\Http\Controllers\PriceGroupController::class, 'assign'])->name('members.store');
        Route::delete('/{id}/members/{customerId}', [\App\Http\Controllers\PriceGroupController::class, 'unassign'])->name('members.destroy');
    });
    Route::middleware('role:owner,manager')->prefix('approval-pin')->name('approval-pin.')->group(function () {
        Route::get('/', [\App\Http\Controllers\DiscountApprovalController::class, 'edit'])->name('edit');
        Route::put('/', [\App\Http\Controllers\DiscountApprovalController::class, 'updatePin'])->middleware('throttle:10,1')->name('update');
        Route::put('/settings', [\App\Http\Controllers\DiscountApprovalController::class, 'updateSettings'])->middleware('role:owner')->name('settings');
    });
    Route::middleware('role:owner,manager')->prefix('loyalty')->name('loyalty.')->group(function () {
        Route::get('/', [\App\Http\Controllers\LoyaltyController::class, 'index'])->name('index');
        Route::put('/settings', [\App\Http\Controllers\LoyaltyController::class, 'updateSettings'])->name('settings');
        Route::post('/vouchers', [\App\Http\Controllers\LoyaltyController::class, 'storeVoucher'])->name('vouchers.store');
        Route::post('/vouchers/{id}/toggle', [\App\Http\Controllers\LoyaltyController::class, 'toggleVoucher'])->name('vouchers.toggle');
        Route::get('/customers/{id}', [\App\Http\Controllers\LoyaltyController::class, 'customer'])->name('customer');
        Route::post('/customers/{id}/adjust', [\App\Http\Controllers\LoyaltyController::class, 'adjust'])->name('adjust');
    });
    Route::middleware('role:owner,manager')->prefix('batches')->name('batches.')->group(function () {
        $controller = \App\Http\Controllers\BatchController::class;
        Route::get('/', [$controller, 'index'])->name('index');
        Route::post('/products/{productId}/track', [$controller, 'track'])->name('track');
        Route::put('/settings', [$controller, 'updateSettings'])->name('settings');
        Route::post('/{id}/write-off', [$controller, 'writeOff'])->name('write-off');
    });
    Route::middleware('role:owner,manager')->prefix('kits')->name('kits.')->group(function () {
        Route::get('/', [\App\Http\Controllers\KitController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\KitController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\KitController::class, 'store'])->name('store');
        Route::get('/{variantId}', [\App\Http\Controllers\KitController::class, 'edit'])->name('edit');
        Route::put('/{variantId}', [\App\Http\Controllers\KitController::class, 'update'])->name('update');
        Route::delete('/{variantId}', [\App\Http\Controllers\KitController::class, 'destroy'])->name('destroy');
    });
    Route::middleware('role:owner,manager')->prefix('data-transfer')->name('data-transfer.')->group(function () {
        $controller = \App\Http\Controllers\DataTransferController::class;
        Route::get('/', [$controller, 'index'])->name('index');
        Route::get('/template/{type}', [$controller, 'template'])->name('template');
        Route::post('/upload/{type}', [$controller, 'upload'])->middleware('throttle:20,1')->name('upload');
        Route::get('/batches/{id}', [$controller, 'preview'])->name('preview');
        Route::post('/batches/{id}/approve', [$controller, 'approve'])->name('approve');
        Route::post('/batches/{id}/cancel', [$controller, 'cancel'])->name('cancel');
        Route::get('/batches/{id}/errors', [$controller, 'errors'])->name('errors');
        Route::get('/export/products', [$controller, 'exportProducts'])->name('export.products');
        Route::get('/export/customers', [$controller, 'exportCustomers'])->name('export.customers');
        Route::get('/export/sales', [$controller, 'exportSales'])->name('export.sales');
    });
    Route::middleware('role:owner,manager')->prefix('catalog-settings')->name('catalog.settings.')->group(function () {
        Route::get('/', [CatalogSettingsController::class, 'edit'])->name('edit');
        Route::put('/', [CatalogSettingsController::class, 'update'])->name('update');
        Route::post('/products', [CatalogSettingsController::class, 'products'])->name('products');
    });
    Route::middleware('role:owner,manager')->prefix('site')->name('site.')->group(function () {
        $controller = \App\Http\Controllers\SiteSettingsController::class;
        Route::get('/', [$controller, 'edit'])->name('edit');
        Route::put('/', [$controller, 'update'])->name('update');
        Route::post('/publish', [$controller, 'publish'])->name('publish');
        Route::get('/preview', [$controller, 'preview'])->name('preview');
        Route::post('/domains', [$controller, 'addDomain'])->name('domains.store');
        Route::post('/domains/{id}/check', [$controller, 'checkDomain'])->name('domains.check');
        Route::delete('/domains/{id}', [$controller, 'removeDomain'])->name('domains.destroy');
        $services = \App\Http\Controllers\SiteServiceController::class;
        Route::get('/layanan', [$services, 'index'])->name('services');
        Route::post('/layanan/saran-seo', [$services, 'suggest'])->middleware('throttle:6,60')->name('services.suggest');
        Route::post('/layanan/saran-seo/simpan', [$services, 'apply'])->name('services.apply');
        Route::post('/layanan/permintaan', [$services, 'requestService'])->middleware('throttle:10,60')->name('services.request');
        Route::post('/layanan/permintaan/{id}/batal', [$services, 'cancel'])->whereUuid('id')->name('services.cancel');
        Route::put('/layanan/domain/{id}', [$services, 'domainDetails'])->whereUuid('id')->name('services.domain');
    });
    Route::middleware('role:owner,manager,cashier')->prefix('pesanan-web')->name('weborders.')->group(function () {
        Route::get('/', [\App\Http\Controllers\WebOrderController::class, 'index'])->name('index');
        Route::put('/{id}', [\App\Http\Controllers\WebOrderController::class, 'update'])->whereUuid('id')->name('update');
    });
    Route::middleware('role:owner')->prefix('sorotan')->name('spotlight.')->group(function () {
        $c = \App\Http\Controllers\SpotlightController::class;
        Route::get('/', [$c, 'index'])->name('index');
        Route::post('/izin', [$c, 'consent'])->name('consent');
        Route::post('/tarik-izin', [$c, 'withdraw'])->name('withdraw');
        Route::post('/undangan/{entryId}', [$c, 'respond'])->whereUuid('entryId')->name('respond');
        Route::post('/keberatan', [$c, 'objection'])->middleware('throttle:5,60')->name('objection');
    });
    Route::prefix('komunitas')->name('community.')->group(function () {
        $c = \App\Http\Controllers\CommunityController::class;
        Route::get('/', [$c, 'index'])->name('index');
        Route::get('/papan', [$c, 'board'])->name('board');
        Route::get('/tulis', [$c, 'create'])->name('create');
        Route::post('/', [$c, 'store'])->middleware('throttle:10,60')->name('store');
        Route::get('/{id}', [$c, 'show'])->whereUuid('id')->name('show');
        Route::delete('/{id}', [$c, 'destroy'])->whereUuid('id')->name('destroy');
        Route::post('/{id}/balas', [$c, 'reply'])->middleware('throttle:30,60')->whereUuid('id')->name('reply');
        Route::post('/{id}/terbaik/{replyId}', [$c, 'best'])->whereUuid(['id', 'replyId'])->name('best');
        Route::post('/balasan/{replyId}/membantu', [$c, 'helpful'])->middleware('throttle:60,1')->whereUuid('replyId')->name('helpful');
        Route::post('/{id}/suara', [$c, 'vote'])->middleware('throttle:60,1')->whereUuid('id')->name('vote');
        Route::post('/laporan/{type}/{id}', [$c, 'report'])->middleware('throttle:20,60')->whereUuid('id')->name('report');
    });
    Route::middleware('role:owner,manager')->prefix('support')->name('support.')->group(function () {
        Route::get('/', [SupportTicketController::class, 'index'])->name('index');
        Route::post('/', [SupportTicketController::class, 'store'])->name('store');
        Route::get('/{ticketId}', [SupportTicketController::class, 'show'])->name('show');
        Route::post('/{ticketId}/reply', [SupportTicketController::class, 'reply'])->name('reply');
    });
    Route::get('/audit-logs', [AuditLogController::class, 'index'])->middleware('role:owner')->name('audit-logs.index');
    Route::get('/reports/profit-loss', [ReportController::class, 'profitLoss'])->middleware('role:owner,manager')->name('reports.profit-loss');
    Route::middleware('role:owner,manager')->prefix('expenses')->name('expenses.')->group(function () {
        Route::get('/', [ExpenseController::class, 'index'])->name('index');
        Route::post('/', [ExpenseController::class, 'store'])->name('store');
        Route::post('/draft', [ExpenseDraftController::class, 'draft'])->middleware('throttle:20,1')->name('draft');
        Route::post('/{id}/void', [ExpenseController::class, 'void'])->name('void');
    });
    Route::middleware('role:owner,manager')->prefix('recipes')->name('recipes.')->group(function () {
        Route::get('/', [RecipeController::class, 'index'])->name('index');
        Route::get('/create', [RecipeController::class, 'create'])->name('create');
        Route::post('/', [RecipeController::class, 'store'])->name('store');
        Route::get('/{variantId}', [RecipeController::class, 'edit'])->name('edit');
        Route::put('/{variantId}', [RecipeController::class, 'update'])->name('update');
        Route::delete('/{variantId}', [RecipeController::class, 'destroy'])->name('destroy');
    });
    Route::middleware('role:owner,manager')->prefix('employees')->name('employees.')->group(function () {
        Route::get('/', [EmployeeController::class, 'index'])->name('index');
        Route::post('/', [EmployeeController::class, 'store'])->name('store');
        Route::get('/{id}', [EmployeeController::class, 'show'])->name('show');
        Route::put('/{id}', [EmployeeController::class, 'update'])->name('update');
        Route::post('/{id}/status/{status}', [EmployeeController::class, 'setStatus'])->name('status');
        Route::post('/{id}/reviews', [EmployeeController::class, 'storeReview'])->name('reviews.store');
    });
    Route::prefix('attendance')->name('attendance.')->group(function () {
        Route::get('/clock', [AttendanceController::class, 'clock'])->name('clock');
        Route::middleware('throttle:30,1')->group(function () {
            Route::post('/clock-in', [AttendanceController::class, 'clockIn'])->name('clock-in');
            Route::post('/clock-out', [AttendanceController::class, 'clockOut'])->name('clock-out');
            Route::post('/leave', [AttendanceController::class, 'requestLeave'])->name('leave');
            Route::post('/overtime', [AttendanceController::class, 'requestOvertime'])->name('overtime');
            Route::post('/damage', [AttendanceController::class, 'reportDamage'])->name('damage');
        });
        Route::middleware('role:owner,manager')->group(function () {
            Route::get('/', [AttendanceController::class, 'index'])->name('index');
            Route::post('/manual', [AttendanceController::class, 'manual'])->name('manual');
            Route::get('/requests', [AttendanceController::class, 'requests'])->name('requests');
            Route::post('/requests/{kind}/{id}', [AttendanceController::class, 'decide'])->name('decide');
            Route::get('/recap', [AttendanceController::class, 'recap'])->name('recap');
            Route::get('/photo/{id}/{kind}', [AttendanceController::class, 'photo'])->name('photo');
            Route::get('/settings', [AttendanceController::class, 'settings'])->name('settings');
            Route::post('/settings', [AttendanceController::class, 'saveSettings'])->name('settings.save');
            Route::post('/shifts', [AttendanceController::class, 'storeShift'])->name('shifts.store');
            Route::post('/employees/{id}', [AttendanceController::class, 'assignEmployee'])->name('employees.assign');
            Route::post('/payroll/{id}/fill', [AttendanceController::class, 'fillPayroll'])->name('payroll.fill');
        });
    });
    Route::middleware('role:owner,manager,cashier')->prefix('inbox')->name('inbox.')->group(function () {
        Route::get('/', [InboxController::class, 'index'])->name('index');
        Route::get('/poll', [InboxController::class, 'poll'])->middleware('throttle:120,1')->name('poll');
        Route::get('/products', [InboxController::class, 'products'])->middleware('throttle:120,1')->name('products');
        Route::get('/media/{messageId}', [InboxController::class, 'media'])->name('media');
        Route::middleware('role:owner')->group(function () {
            Route::get('/settings', [InboxController::class, 'settings'])->name('settings');
            Route::post('/settings', [InboxController::class, 'saveSettings'])->name('settings.save');
        });
        Route::middleware('role:owner,manager')->group(function () {
            Route::post('/quick-replies', [InboxController::class, 'storeQuickReply'])->name('quick-replies.store');
            Route::delete('/quick-replies/{id}', [InboxController::class, 'destroyQuickReply'])->name('quick-replies.destroy');
        });
        Route::post('/{id}/send', [InboxController::class, 'send'])->middleware('throttle:60,1')->name('send');
        Route::post('/{id}/file', [InboxController::class, 'sendFile'])->middleware('throttle:30,1')->name('file');
        Route::post('/{id}/private-reply', [InboxController::class, 'privateReply'])->middleware('throttle:30,1')->name('private-reply');
        Route::post('/{id}/suggest', [InboxController::class, 'suggest'])->middleware('throttle:20,1')->name('suggest');
        Route::post('/{id}/template', [InboxController::class, 'sendTemplate'])->middleware('throttle:30,1')->name('template');
        Route::post('/{id}/assign', [InboxController::class, 'assign'])->name('assign');
        Route::post('/{id}/label', [InboxController::class, 'label'])->name('label');
        Route::post('/{id}/resolve', [InboxController::class, 'resolve'])->name('resolve');
        Route::post('/{id}/reopen', [InboxController::class, 'reopen'])->name('reopen');
    });
    Route::middleware('role:owner,manager')->prefix('asisten-ai')->name('ai.')->group(function () {
        Route::get('/', [AiAssistantController::class, 'index'])->name('index');
        Route::get('/ringkasan', [AiAssistantController::class, 'summaries'])->name('summaries');
        Route::get('/temuan', [AiAssistantController::class, 'insights'])->name('insights');
        Route::post('/tanya', [AiAssistantController::class, 'ask'])->middleware('throttle:20,1')->name('ask');
        Route::middleware('role:owner')->group(function () {
            Route::get('/pengaturan', [AiAssistantController::class, 'settings'])->name('settings');
            Route::put('/pengaturan', [AiAssistantController::class, 'saveSettings'])->name('settings.save');
        });
    });
    Route::middleware('role:owner,manager')->prefix('payroll')->name('payroll.')->group(function () {
        Route::get('/', [PayrollController::class, 'index'])->name('index');
        Route::post('/', [PayrollController::class, 'store'])->name('store');
        Route::middleware('role:owner')->group(function () {
            Route::get('/settings', [PayrollController::class, 'settings'])->name('settings');
            Route::put('/settings', [PayrollController::class, 'saveSettings'])->name('settings.save');
        });
        Route::get('/{id}', [PayrollController::class, 'show'])->name('show');
        Route::put('/{id}/items', [PayrollController::class, 'updateItems'])->name('items.update');
        Route::post('/{id}/recalculate', [PayrollController::class, 'recalculate'])->name('recalculate');
        Route::get('/{id}/export', [PayrollController::class, 'export'])->name('export');
        Route::delete('/{id}', [PayrollController::class, 'destroy'])->name('destroy');
        Route::get('/{id}/slip/{itemId}', [PayrollController::class, 'slip'])->name('slip');
        Route::middleware('role:owner')->group(function () {
            Route::post('/{id}/post', [PayrollController::class, 'post'])->name('post');
            Route::post('/{id}/pay', [PayrollController::class, 'pay'])->name('pay');
            Route::post('/{id}/remit', [PayrollController::class, 'remit'])->name('remit');
        });
    });
    Route::middleware('role:owner,manager,cashier')->prefix('dine-in')->name('dinein.')->group(function () {
        $c = \App\Http\Controllers\DineInController::class;
        Route::get('/', [$c, 'tables'])->name('tables');
        Route::post('/tables/{tableId}/open', [$c, 'open'])->name('open');
        Route::post('/orders', [$c, 'openLoose'])->name('open-loose');
        Route::get('/orders/{id}', [$c, 'order'])->name('order');
        Route::post('/orders/{id}/items', [$c, 'addItem'])->name('items.add');
        Route::put('/orders/{id}/items/{itemId}', [$c, 'updateItem'])->name('items.update');
        Route::delete('/orders/{id}/items/{itemId}', [$c, 'removeDraft'])->name('items.remove');
        Route::post('/orders/{id}/items/{itemId}/cancel', [$c, 'cancelItem'])->name('items.cancel');
        Route::post('/orders/{id}/send', [$c, 'send'])->name('send');
        Route::post('/orders/{id}/bill-request', [$c, 'requestBill'])->name('bill-request');
        Route::post('/orders/{id}/move', [$c, 'move'])->name('move');
        Route::post('/orders/{id}/merge', [$c, 'merge'])->name('merge');
        Route::post('/orders/{id}/close', [$c, 'close'])->name('close');
        Route::post('/orders/{id}/pay', [$c, 'pay'])->middleware('throttle:30,1')->name('pay');
        Route::get('/kitchen', [$c, 'kitchen'])->name('kitchen');
        Route::post('/tickets/{ticketId}/status', [$c, 'ticketStatus'])->name('ticket.status');
        Route::get('/tickets/{ticketId}/print', [$c, 'ticketPrint'])->name('ticket.print');
        Route::middleware('role:owner,manager')->prefix('setup')->group(function () {
            $s = \App\Http\Controllers\DineInSetupController::class;
            Route::get('/', [$s, 'index'])->name('setup');
            Route::post('/areas', [$s, 'storeArea'])->name('setup.areas');
            Route::post('/tables', [$s, 'storeTables'])->name('setup.tables');
            Route::post('/stations', [$s, 'storeStation'])->name('setup.stations');
            Route::post('/categories/{categoryId}/station', [$s, 'categoryStation'])->name('setup.category-station');
            Route::post('/groups', [$s, 'storeGroup'])->name('setup.groups');
            Route::post('/groups/{groupId}/modifiers', [$s, 'storeModifier'])->name('setup.modifiers');
            Route::post('/attach', [$s, 'attachGroups'])->name('setup.attach');
            Route::delete('/{type}/{id}', [$s, 'deactivate'])->name('setup.deactivate');
        });
    });
    Route::middleware('role:owner,manager')->prefix('advances')->name('advances.')->group(function () {
        Route::get('/', [\App\Http\Controllers\AdvanceController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\AdvanceController::class, 'store'])->name('store');
        Route::get('/{id}', [\App\Http\Controllers\AdvanceController::class, 'show'])->name('show');
        Route::post('/{id}/repay', [\App\Http\Controllers\AdvanceController::class, 'repay'])->name('repay');
        Route::post('/{id}/cancel', [\App\Http\Controllers\AdvanceController::class, 'cancel'])->middleware('role:owner')->name('cancel');
    });
    Route::middleware('role:owner,manager')->prefix('assets')->name('assets.')->group(function () {
        Route::get('/', [AssetController::class, 'index'])->name('index');
        Route::get('/report', [AssetController::class, 'report'])->name('report');
        Route::get('/labels', [\App\Http\Controllers\AssetStocktakeController::class, 'labels'])->name('labels');
        Route::get('/stocktakes', [\App\Http\Controllers\AssetStocktakeController::class, 'index'])->name('stocktakes.index');
        Route::post('/stocktakes', [\App\Http\Controllers\AssetStocktakeController::class, 'store'])->name('stocktakes.store');
        Route::get('/stocktakes/{id}', [\App\Http\Controllers\AssetStocktakeController::class, 'show'])->name('stocktakes.show');
        Route::post('/stocktakes/{id}/scan', [\App\Http\Controllers\AssetStocktakeController::class, 'scan'])->middleware('throttle:120,1')->name('stocktakes.scan');
        Route::post('/stocktakes/{id}/items/{itemId}', [\App\Http\Controllers\AssetStocktakeController::class, 'updateItem'])->name('stocktakes.item');
        Route::post('/stocktakes/{id}/complete', [\App\Http\Controllers\AssetStocktakeController::class, 'complete'])->name('stocktakes.complete');
        Route::get('/damage-reports', [AssetController::class, 'damageReports'])->name('damage.index');
        Route::get('/damage-reports/{reportId}/photo', [AssetController::class, 'damagePhoto'])->name('damage.photo');
        Route::post('/damage-reports/{reportId}/take', [AssetController::class, 'takeDamage'])->name('damage.take');
        Route::post('/damage-reports/{reportId}/resolve', [AssetController::class, 'resolveDamage'])->name('damage.resolve');
        Route::post('/', [AssetController::class, 'store'])->name('store');
        Route::post('/depreciation', [AssetController::class, 'postDepreciation'])->name('depreciation.store');
        Route::post('/settings', [AssetController::class, 'saveSettings'])->name('settings.save');
        Route::post('/{id}/acquisition', [AssetController::class, 'acquisition'])->name('acquisition.store');
        Route::get('/{id}', [AssetController::class, 'show'])->name('show');
        Route::put('/{id}', [AssetController::class, 'update'])->name('update');
        Route::patch('/{id}/status', [AssetController::class, 'toggleStatus'])->name('status');
        Route::delete('/{id}', [AssetController::class, 'destroy'])->name('destroy');
        Route::post('/{id}/restore', [AssetController::class, 'restore'])->name('restore');
        Route::post('/{id}/attachments', [AssetController::class, 'storeAttachment'])->middleware('throttle:30,1')->name('attachments.store');
        Route::get('/{id}/attachments/{attachmentId}', [AssetController::class, 'attachment'])->name('attachments.show');
        Route::delete('/{id}/attachments/{attachmentId}', [AssetController::class, 'destroyAttachment'])->name('attachments.destroy');
        Route::post('/{id}/remind-whatsapp', [AssetController::class, 'remindWhatsapp'])->middleware('throttle:30,1')->name('remind-whatsapp');
        Route::post('/{id}/maintenance', [AssetController::class, 'storeMaintenance'])->name('maintenance.store');
        Route::post('/{id}/dispose', [AssetController::class, 'dispose'])->name('dispose');
    });
    Route::middleware('role:owner,manager')->prefix('purchasing')->name('purchasing.')->group(function () {
        Route::get('/restock', [RestockController::class, 'index'])->name('restock');
        Route::post('/restock/draft', [RestockController::class, 'draft'])->name('restock.draft');
        Route::post('/scan', [PurchaseScanController::class, 'scan'])->middleware('throttle:20,1')->name('scan');
        Route::get('/scan/review', [PurchaseScanController::class, 'review'])->name('scan.review');
        Route::post('/scan/create', [PurchaseScanController::class, 'create'])->name('scan.create');
        Route::post('/orders/{id}/approve', [PurchasingController::class, 'approve'])->name('approve');
        Route::post('/orders/{id}/whatsapp', [PurchasingController::class, 'whatsapp'])->name('whatsapp');
        Route::post('/orders/{id}/cancel', [PurchasingController::class, 'cancel'])->name('cancel');
        Route::post('/orders/{id}/bills/pay-all', [PurchasingController::class, 'payAllBills'])->name('pay-all');
        Route::post('/bills/{billId}/pay', [PurchasingController::class, 'pay'])->name('pay');
        Route::get('/bills/{billId}/payments/{paymentId}/proof', [PurchasingController::class, 'supplierBillPaymentProof'])->name('bill-payment-proof');
        Route::get('/aging', [PurchasingController::class, 'aging'])->name('aging');
        Route::get('/bills/{billId}/return', [PurchaseReturnController::class, 'create'])->name('return.create');
        Route::post('/bills/{billId}/return', [PurchaseReturnController::class, 'store'])->name('return.store');
        Route::post('/returns/{returnId}/refund', [PurchaseReturnController::class, 'refund'])->name('return.refund');
    });
});
