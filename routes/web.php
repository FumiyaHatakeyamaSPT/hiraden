<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\OfficeController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SharingController;
use App\Http\Middleware\ActiveSession;
use App\Http\Middleware\AuthorizeCompanyProvisioning;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->file(public_path('workspace.html'), ['Cache-Control' => 'no-cache']))->name('login');
Route::get('/first-login', fn () => response()->file(public_path('workspace.html'), ['Cache-Control' => 'no-cache']))->name('first-login');
Route::middleware(['throttle:12,1,provision:', AuthorizeCompanyProvisioning::class])->group(function () {
    Route::get('/provision', [SessionController::class, 'showProvisionForm']);
    Route::post('/provision', [SessionController::class, 'registerCompany']);
});
Route::prefix('api')->group(function () {
    Route::get('token', fn () => response()->json(['csrf' => csrf_token()])->header('Cache-Control', 'no-store'))->middleware('throttle:240,1,csrf-token:');
    Route::post('login', [SessionController::class, 'login'])->middleware('throttle:8,1,login:');
    Route::post('reset', [AccountController::class, 'reset'])->middleware('throttle:4,5,password-reset-request:');
    Route::post('setup', [AccountController::class, 'reset'])->defaults('kind', 'setup')->middleware('throttle:4,5,initial-setup-request:');
    Route::post('verify/setup', [AccountController::class, 'verify'])->defaults('kind', 'setup')->middleware('throttle:8,5,initial-setup-verify:');
    Route::post('verify/{kind}', [AccountController::class, 'verify'])->where('kind', 'password')->middleware('throttle:8,5,password-reset-verify:');
    Route::post('password', [AccountController::class, 'password'])->middleware(['throttle:8,5,password-change:', ActiveSession::class]);
    Route::post('accounts/{account}/email', [AccountController::class, 'email'])->middleware(['throttle:4,5,email-change-request:', ActiveSession::class]);
    Route::post('accounts/{account}/mfa', [AccountController::class, 'mfa'])->middleware(['throttle:8,5,mfa:', ActiveSession::class]);
    Route::post('email/{kind}', [AccountController::class, 'verify'])->where('kind', 'email')->middleware(['throttle:8,5,email-change-verify:', ActiveSession::class]);
    Route::middleware(['throttle:240,1,work:', ActiveSession::class])->group(function () {
        Route::get('session', [SessionController::class, 'current']);
        Route::post('logout', [SessionController::class, 'logout']);
        Route::get('accounts', [AccountController::class, 'index']);
        Route::post('accounts', [AccountController::class, 'create']);
        Route::patch('accounts/{account}', [AccountController::class, 'update']);
        Route::get('access', [CustomerController::class, 'access']);
        Route::get('customers', [CustomerController::class, 'index']);
        Route::get('customers/{customer}', [CustomerController::class, 'show'])->whereUuid('customer');
        Route::put('customers/{id}', [CustomerController::class, 'save'])->whereUuid('id');
        Route::put('customers/{customer}/reports/{id}', [ReportController::class, 'save'])->whereUuid(['customer', 'id']);
        Route::get('reports/{report}/pdf/{part}', [ReportController::class, 'pdf'])->whereUuid('report');
        Route::get('customers/{customer}/people', [SharingController::class, 'people']);
        Route::post('customers/{customer}/people', [SharingController::class, 'assign']);
        Route::post('customers/{customer}/transfers', [SharingController::class, 'requestTransfer']);
        Route::get('transfers', [SharingController::class, 'transfers']);
        Route::post('transfers/{id}', [SharingController::class, 'decide'])->whereNumber('id');
        Route::get('archive', [OfficeController::class, 'archive']);
        Route::post('archive/{type}/{id}', [OfficeController::class, 'archiveAction'])->whereIn('type', ['customer', 'report'])->whereUuid('id');
        Route::get('reports', [OfficeController::class, 'reports']);
        Route::get('office/invoices', [OfficeController::class, 'invoices']);
        Route::get('office/billing-settings', [OfficeController::class, 'billingSettings']);
    });
});
