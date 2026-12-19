<?php

use App\Http\Controllers\Api\ApiV1Controller;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.')->group(function () {
    Route::get('/openapi.json', [ApiV1Controller::class, 'openapi'])->middleware('throttle:60,1')->name('openapi');

    Route::middleware('api.token:read')->group(function () {
        Route::get('/products', [ApiV1Controller::class, 'products'])->name('products');
        Route::get('/stock', [ApiV1Controller::class, 'stock'])->name('stock');
        Route::get('/customers', [ApiV1Controller::class, 'customers'])->name('customers');
        Route::get('/sales', [ApiV1Controller::class, 'sales'])->name('sales');
        Route::get('/sales/{id}', [ApiV1Controller::class, 'sale'])->name('sale');
        Route::get('/reports/summary', [ApiV1Controller::class, 'summary'])->name('summary');
    });
    Route::middleware('api.token:write')->group(function () {
        Route::post('/customers', [ApiV1Controller::class, 'storeCustomer'])->name('customers.store');
        Route::post('/sales', [ApiV1Controller::class, 'storeSale'])->name('sales.store');
    });
});
