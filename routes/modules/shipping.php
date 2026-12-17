<?php

use App\Http\Controllers\Shipping\ContainerController;
use App\Http\Controllers\Shipping\ContainerTrackingController;
use App\Http\Controllers\Shipping\FreightBillController;
use App\Http\Controllers\Shipping\FreightRequestController;
use App\Http\Controllers\Shipping\ShipmentCertificateController;
use App\Http\Controllers\Shipping\ShipmentController;
use Illuminate\Support\Facades\Route;

// Shipping and the container follow-up (spec §5.5), screen `containers`. Required inside the
// auth group of routes/web.php, where $pres is in scope. Reading needs containers.view,
// every write containers.edit.

// Shipments (bookings) are never deleted: containers and order steps refer to them.
$pres('shipments', ShipmentController::class, 'containers', except: ['destroy']);
Route::post('shipments/{shipment}/orders', [ShipmentController::class, 'bookOrder'])
    ->whereNumber('shipment')->middleware('can:containers.edit')->name('shipments.orders.store');
Route::delete('shipments/{shipment}/orders/{supplierOrder}', [ShipmentController::class, 'unbookOrder'])
    ->whereNumber(['shipment', 'supplierOrder'])->middleware('can:containers.edit')->name('shipments.orders.destroy');

// Containers: the board (index), a container's page, its edit form. A container is added on
// its shipment's page and never deleted.
$pres('containers', ContainerController::class, 'containers', except: ['create', 'store', 'destroy']);
Route::post('shipments/{shipment}/containers', [ContainerController::class, 'store'])
    ->whereNumber('shipment')->middleware('can:containers.edit')->name('containers.store');
Route::get('containers/{container}/packing-list', [ContainerController::class, 'packingList'])
    ->whereNumber('container')->middleware('can:containers.view')->name('containers.packing-list');
// S5 1.6: the loading plan, before loading; printable to send or keep.
Route::put('containers/{container}/plan', [ContainerController::class, 'savePlan'])
    ->whereNumber('container')->middleware('can:containers.edit')->name('containers.plan.update');
Route::get('containers/{container}/plan', [ContainerController::class, 'printPlan'])
    ->whereNumber('container')->middleware('can:containers.view')->name('containers.plan.print');
Route::get('containers/{container}/commercial-invoice', [ContainerController::class, 'commercialInvoice'])
    ->whereNumber('container')->middleware(['can:containers.view', 'can:proforma_invoices.view'])->name('containers.commercial-invoice');

// S7 2.10: permissions for another client's goods (management's needs containers.approve, checked by the writer).
Route::post('containers/{container}/permissions', [ContainerController::class, 'grantPermission'])
    ->whereNumber('container')->middleware('can:containers.edit')->name('containers.permissions.store');

// Status events and loads: append-only rows (I2, I6, I8).
Route::post('containers/{container}/events', [ContainerTrackingController::class, 'storeEvent'])
    ->whereNumber('container')->middleware('can:containers.edit')->name('containers.events.store');
Route::post('containers/{container}/loads', [ContainerTrackingController::class, 'storeLoad'])
    ->whereNumber('container')->middleware('can:containers.edit')->name('containers.loads.store');
Route::post('containers/{container}/unloads', [ContainerTrackingController::class, 'storeUnload'])
    ->whereNumber('container')->middleware('can:containers.edit')->name('containers.unloads.store');

// S7 2.8: freight prices asked of shipping agents, offered to the client, the client's choice booked.
Route::middleware('can:containers.view')->group(function () {
    Route::get('freight-requests', [FreightRequestController::class, 'index'])->name('freight-requests.index');
    Route::get('freight-requests/{freightRequest}', [FreightRequestController::class, 'show'])->whereNumber('freightRequest')->name('freight-requests.show');
});
Route::middleware('can:containers.edit')->group(function () {
    Route::get('freight-requests/create', [FreightRequestController::class, 'create'])->name('freight-requests.create');
    Route::post('freight-requests', [FreightRequestController::class, 'store'])->name('freight-requests.store');
    Route::put('freight-requests/{freightRequest}', [FreightRequestController::class, 'update'])->whereNumber('freightRequest')->name('freight-requests.update');
    Route::post('freight-requests/{freightRequest}/ask', [FreightRequestController::class, 'ask'])->whereNumber('freightRequest')->name('freight-requests.ask');
    Route::post('freight-requests/{freightRequest}/quotes', [FreightRequestController::class, 'storeQuote'])->whereNumber('freightRequest')->name('freight-requests.quotes.store');
    Route::post('freight-quotes/{freightQuote}/withdraw', [FreightRequestController::class, 'withdrawQuote'])->whereNumber('freightQuote')->name('freight-quotes.withdraw');
    Route::post('freight-requests/{freightRequest}/offer', [FreightRequestController::class, 'offer'])->whereNumber('freightRequest')->name('freight-requests.offer');
    Route::post('freight-requests/{freightRequest}/confirm', [FreightRequestController::class, 'confirm'])->whereNumber('freightRequest')->name('freight-requests.confirm');
    Route::post('freight-requests/{freightRequest}/book', [FreightRequestController::class, 'book'])->whereNumber('freightRequest')->name('freight-requests.book');
    Route::post('freight-requests/{freightRequest}/cancel', [FreightRequestController::class, 'cancel'])->whereNumber('freightRequest')->name('freight-requests.cancel');
});

// S7 2.11: the container's SABER shipment certificate (SC): asked for from a certificate agent once the
// goods are matched, recorded with its scan, voided once with a reason.
Route::post('containers/{container}/sc/request', [ShipmentCertificateController::class, 'request'])
    ->whereNumber('container')->middleware('can:containers.edit')->name('containers.sc.request');
Route::post('containers/{container}/sc', [ShipmentCertificateController::class, 'store'])
    ->whereNumber('container')->middleware('can:containers.edit')->name('containers.sc.store');
Route::post('shipment-certificates/{sc}/void', [ShipmentCertificateController::class, 'void'])
    ->whereNumber('sc')->middleware('can:containers.edit')->name('containers.sc.void');

// S7 2.12: the shipping agent's freight bill of a container, and the container's invoice to each client
// (by selling price or by commission) once its costs are complete.
Route::post('containers/{container}/freight-bills', [FreightBillController::class, 'store'])
    ->whereNumber('container')->middleware('can:containers.edit')->name('containers.freight-bills.store');
Route::post('freight-bills/{bill}/void', [FreightBillController::class, 'void'])
    ->whereNumber('bill')->middleware('can:containers.edit')->name('containers.freight-bills.void');
Route::put('containers/{container}/invoice-basis', [ContainerController::class, 'updateInvoiceBasis'])
    ->whereNumber('container')->middleware('can:containers.edit')->name('containers.invoice-basis');
Route::get('containers/{container}/invoice', [ContainerController::class, 'invoice'])
    ->whereNumber('container')->middleware(['can:containers.view', 'can:proforma_invoices.view'])->name('containers.invoice');
