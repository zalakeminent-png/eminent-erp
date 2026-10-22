<?php

use App\Http\Controllers\Api\V1\Orders\DispatchController;
use App\Http\Controllers\Api\V1\Orders\DispatchWorkflowController;
use App\Http\Controllers\Api\V1\Orders\OrderController;
use App\Http\Controllers\Api\V1\Orders\RawMaterialRequestController;
use Illuminate\Support\Facades\Route;

/*
| Order Sheet, dispatches and raw material requests (from OrderFlow).
| Included inside the authenticated /api/v1 group.
*/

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
