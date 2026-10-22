<?php

use App\Http\Controllers\Api\V1\Sales\CustomerController;
use App\Http\Controllers\Api\V1\Sales\CustomerDocumentController;
use App\Http\Controllers\Api\V1\Sales\SalesCompanyController;
use Illuminate\Support\Facades\Route;

/*
| Sales masters (from OrderFlow): selling companies, customers and customer
| documents. Included inside the authenticated /api/v1 group.
*/

Route::controller(SalesCompanyController::class)->prefix('sales-companies')->whereNumber('salesCompany')->group(function () {
    Route::get('options', 'options')->middleware('permission:sales-companies.view|customers.view|skus.view|orders.view');
    Route::get('/', 'index')->middleware('permission:sales-companies.view');
    Route::post('/', 'store')->middleware('permission:sales-companies.create');
    Route::get('{salesCompany}', 'show')->middleware('permission:sales-companies.view');
    Route::put('{salesCompany}', 'update')->middleware('permission:sales-companies.update');
    Route::patch('{salesCompany}/status', 'updateStatus')->middleware('permission:sales-companies.update|sales-companies.deactivate');
    Route::post('{salesCompany}/logo', 'uploadLogo')->middleware('permission:sales-companies.update');
    Route::delete('{salesCompany}/logo', 'removeLogo')->middleware('permission:sales-companies.update');
});

Route::controller(CustomerController::class)->prefix('customers')->whereNumber('customer')->group(function () {
    Route::get('options', 'options')->middleware('permission:customers.view|orders.create|orders.update');
    Route::get('template', 'template')->middleware('permission:customers.import');
    Route::post('import', 'import')->middleware('permission:customers.import');
    Route::get('/', 'index')->middleware('permission:customers.view');
    Route::post('/', 'store')->middleware('permission:customers.create');
    Route::get('{customer}', 'show')->middleware('permission:customers.view');
    Route::put('{customer}', 'update')->middleware('permission:customers.update');
    Route::patch('{customer}/status', 'updateStatus')->middleware('permission:customers.update|customers.deactivate');
    Route::delete('{customer}', 'destroy')->middleware('permission:customers.delete');
});

Route::controller(CustomerDocumentController::class)->whereNumber(['customer', 'document'])->group(function () {
    Route::post('customers/{customer}/documents', 'store')->middleware('permission:customer-documents.create');
    Route::get('customer-documents/{document}/download', 'download')->middleware('permission:customer-documents.view');
    Route::delete('customer-documents/{document}', 'destroy')->middleware('permission:customer-documents.delete');
});
