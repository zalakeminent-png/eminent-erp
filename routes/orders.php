<?php

use App\Http\Controllers\Api\V1\Orders\DispatchController;
use App\Http\Controllers\Api\V1\Orders\DispatchWorkflowController;
use App\Http\Controllers\Api\V1\Orders\NotificationController;
use App\Http\Controllers\Api\V1\Orders\OrderController;
use App\Http\Controllers\Api\V1\Orders\OrderDocumentController;
use App\Http\Controllers\Api\V1\Orders\OrderReportController;
use App\Http\Controllers\Api\V1\Orders\PackingController;
use App\Http\Controllers\Api\V1\Orders\RawMaterialRequestController;
use App\Http\Controllers\Api\V1\Orders\RawMaterialWorkflowController;
use Illuminate\Support\Facades\Route;

/*
| Order Sheet, dispatches and raw material requests (from OrderFlow).
| Included inside the authenticated /api/v1 group.
*/

Route::controller(OrderReportController::class)->prefix('orders')->middleware('permission:orders.view')->group(function () {
    Route::get('overview', 'overview');
    Route::get('pending-shipments', 'pendingShipments');
    Route::get('reports', 'reports');
    Route::get('reports/{report}', 'export')->where('report', '[a-z-]+')->middleware('permission:orders.export');
});

Route::controller(OrderController::class)->prefix('orders')->whereNumber('order')->group(function () {
    Route::get('form-options', 'formOptions')->middleware('permission:orders.create|orders.update');
    Route::get('next-number', 'nextNumber')->middleware('permission:orders.create');
    Route::get('/', 'index')->middleware('permission:orders.view');
    Route::post('/', 'store')->middleware('permission:orders.create');
    Route::get('{order}', 'show')->middleware('permission:orders.view');
    Route::put('{order}', 'update')->middleware('permission:orders.update');
    Route::patch('{order}/status', 'updateStatus')->middleware('permission:orders.update|orders.production');
    Route::post('{order}/comments', 'storeComment')->middleware('permission:orders.update|orders.production');
    Route::delete('{order}', 'destroy')->middleware('permission:orders.delete');
});
Route::get('dispatches', [DispatchController::class, 'index'])->middleware('permission:dispatch.view');

Route::controller(DispatchWorkflowController::class)->whereNumber(['order', 'dispatch'])->group(function () {
    Route::get('orders/{order}/dispatch-lines', 'lines')->middleware('permission:dispatch.create|dispatch.approve');
    // Factory
    Route::post('orders/{order}/dispatches', 'store')->middleware('permission:dispatch.create');
    Route::put('dispatches/{dispatch}', 'resubmit')->middleware('permission:dispatch.create');
    Route::post('dispatches/{dispatch}/withdraw', 'withdraw')->middleware('permission:dispatch.create');
    // Office
    Route::post('dispatches/{dispatch}/approve', 'approve')->middleware('permission:dispatch.approve');
    Route::post('dispatches/{dispatch}/reject', 'reject')->middleware('permission:dispatch.approve');
    Route::patch('dispatches/{dispatch}', 'update')->middleware('permission:dispatch.approve');
    Route::post('dispatches/{dispatch}/deliver', 'deliver')->middleware('permission:dispatch.approve');
});
Route::get('raw-material-requests', [RawMaterialRequestController::class, 'index'])->middleware('permission:raw-material-requests.view');

Route::controller(RawMaterialWorkflowController::class)->whereNumber(['order', 'rawMaterialRequest'])->group(function () {
    Route::get('raw-material-requests/form-options', 'formOptions')->middleware('permission:raw-material-requests.create|raw-material-requests.update');
    Route::post('orders/{order}/raw-material-requests', 'store')->middleware('permission:raw-material-requests.create');
    Route::put('raw-material-requests/{rawMaterialRequest}', 'update')->middleware('permission:raw-material-requests.create');
    Route::post('raw-material-requests/{rawMaterialRequest}/cancel', 'cancel')->middleware('permission:raw-material-requests.create|raw-material-requests.cancel');
    Route::put('raw-material-requests/{rawMaterialRequest}/ordering', 'saveOrdering')->middleware('permission:raw-material-requests.update');
});

Route::controller(PackingController::class)->prefix('orders/{order}')->whereNumber('order')->group(function () {
    Route::put('packing-list', 'savePackingList')->middleware('permission:orders.production');
    Route::put('export-details', 'saveExportDetails')->middleware('permission:orders.update');
    Route::put('bill-ship', 'saveBillShip')->middleware('permission:orders.update');
});

// Order documents: office only, as in OrderFlow.
Route::controller(OrderDocumentController::class)->whereNumber(['order', 'document'])->middleware('permission:orders.update')->group(function () {
    Route::post('orders/{order}/documents', 'store');
    Route::post('order-documents/{document}', 'update');
    Route::get('order-documents/{document}/download', 'download');
    Route::delete('order-documents/{document}', 'destroy');
});

Route::get('order-notifications', [NotificationController::class, 'index'])->middleware('permission:orders.view');
Route::post('order-notifications/read', [NotificationController::class, 'markRead'])->middleware('permission:orders.view');
