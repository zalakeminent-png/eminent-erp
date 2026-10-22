<?php

use App\Http\Controllers\Api\V1\Orders\DispatchController;
use App\Http\Controllers\Api\V1\Orders\OrderController;
use App\Http\Controllers\Api\V1\Orders\RawMaterialRequestController;
use Illuminate\Support\Facades\Route;

/*
| Order Sheet, dispatches and raw material requests (from OrderFlow).
| Included inside the authenticated /api/v1 group.
*/

Route::get('orders', [OrderController::class, 'index'])->middleware('permission:orders.view');
Route::get('orders/{order}', [OrderController::class, 'show'])->whereNumber('order')->middleware('permission:orders.view');
Route::get('dispatches', [DispatchController::class, 'index'])->middleware('permission:dispatch.view');
Route::get('raw-material-requests', [RawMaterialRequestController::class, 'index'])->middleware('permission:raw-material-requests.view');
