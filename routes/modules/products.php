<?php

use App\Http\Controllers\Products\CertificateController;
use App\Http\Controllers\Products\ProductController;
use App\Http\Controllers\Products\ServiceRequestController;
use Illuminate\Support\Facades\Route;

// The product catalog (screen `products`, spec §3.2). Products are deactivated, never deleted.
// Required inside the auth group of routes/web.php, where $pres is in scope.

// The photo is served to any signed-in user (the PI print and the follow-up board show it).
// Registered before the resource so products/{product} never captures it.
Route::get('products/{product}/photo', [ProductController::class, 'photo'])->whereNumber('product')->name('products.photo');
Route::delete('products/{product}/photo', [ProductController::class, 'destroyPhoto'])->whereNumber('product')->middleware('can:products.edit')->name('products.photo.destroy');
Route::post('products/{product}/deactivate', [ProductController::class, 'deactivate'])->whereNumber('product')->middleware('can:products.edit')->name('products.deactivate');
Route::post('products/{product}/reactivate', [ProductController::class, 'reactivate'])->whereNumber('product')->middleware('can:products.edit')->name('products.reactivate');

// S7 (spec §5.10): an item's SABER product certificates.
Route::post('products/{product}/certificates', [CertificateController::class, 'store'])->whereNumber('product')->middleware('can:products.edit')->name('products.certificates.store');
Route::post('product-certificates/{certificate}/void', [CertificateController::class, 'void'])->whereNumber('certificate')->middleware('can:products.edit')->name('products.certificates.void');

// S7 2.4: a PC asked for from a certificate agent, a design from a designer (products.edit or
// proforma_invoices.edit, checked in the controller).
Route::post('service-requests', [ServiceRequestController::class, 'store'])->name('service-requests.store');
Route::post('service-requests/{serviceRequest}/close', [ServiceRequestController::class, 'close'])->whereNumber('serviceRequest')->name('service-requests.close');

$pres('products', ProductController::class, 'products', except: ['destroy']);
