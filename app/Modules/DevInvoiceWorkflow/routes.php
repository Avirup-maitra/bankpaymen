<?php

use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\EnsureMfaVerified;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\PrivateResponseHeaders;
use App\Modules\DevInvoiceWorkflow\Access;
use App\Modules\DevInvoiceWorkflow\BatchController;
use App\Modules\DevInvoiceWorkflow\BulkController;
use App\Modules\DevInvoiceWorkflow\DistributionController;
use App\Modules\DevInvoiceWorkflow\IntegrationController;
use App\Modules\DevInvoiceWorkflow\InvoiceController;
use App\Modules\DevInvoiceWorkflow\SetupController;
use App\Modules\DevInvoiceWorkflow\SupplierController;
use App\Modules\DevInvoiceWorkflow\SupplierProfileController;
use App\Modules\DevInvoiceWorkflow\SupplierRequestController;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::prefix('dev-module/invoices')->name('devinv.')->middleware([
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    StartSession::class,
    Access::class,
    EnsureActiveAccount::class,
    EnsureMfaVerified::class,
    EnsurePasswordChanged::class,
    ShareErrorsFromSession::class,
    ValidateCsrfToken::class,
    PrivateResponseHeaders::class,
])->group(function () {
    Route::post('workbench/sets', [DistributionController::class, 'save'])->name('sets');
    Route::post('workbench/validate', [DistributionController::class, 'validateEntry'])->name('preflight');
    Route::match(['get', 'post'], 'workbench/bulk', [BulkController::class, 'index'])->name('bulk');
    Route::get('workbench/bulk/template', [BulkController::class, 'template'])->name('bulk.template');
    Route::get('batches', [BatchController::class, 'index'])->name('batches');
    Route::post('batches', [BatchController::class, 'create'])->name('batchCreate');
    Route::post('batches/{id}/submit', [BatchController::class, 'submit'])->whereNumber('id')->name('submitBatch');
    Route::get('setup', [SetupController::class, 'index'])->name('setup');
    Route::post('setup', [SetupController::class, 'store'])->name('configure');
    Route::match(['get', 'post'], 'integration/accounting', [IntegrationController::class, 'accounting'])->name('accounting');
    Route::get('integration/dashboard', [IntegrationController::class, 'dashboard'])->name('dashboard');
    Route::get('integration', [IntegrationController::class, 'index'])->name('integration');
    Route::get('suppliers', [SupplierController::class, 'index'])->name('suppliers');
    Route::post('suppliers', [SupplierController::class, 'store'])->name('supplierStore');
    Route::get('suppliers/requests', [SupplierRequestController::class, 'index'])->name('requests');
    Route::post('suppliers/requests', [SupplierRequestController::class, 'store'])->name('requests.save');
    Route::get('suppliers/{vendor}/profile', [SupplierProfileController::class, 'show'])->whereNumber('vendor')->name('profile');
    Route::post('suppliers/{vendor}/profile', [SupplierProfileController::class, 'update'])->whereNumber('vendor')->name('profile.update');
    Route::get('suppliers/{vendor}/packet', [SupplierProfileController::class, 'packet'])->whereNumber('vendor')->name('profile.packet');
    Route::get('suppliers/template', [SupplierController::class, 'template'])->name('template');
    foreach (['' => 'index', 'new' => 'create', '{ref}' => 'show', '{ref}/edit' => 'edit', '{ref}/verify' => 'verify', '{ref}/certificate' => 'certificate', '{ref}/files/{id}' => 'download'] as $path => $method) {
        Route::get($path, [InvoiceController::class, $method])->name($method);
    }
    Route::post('save/{ref?}', [InvoiceController::class, 'save'])->name('save');
    Route::post('{ref}/action', [InvoiceController::class, 'action'])->name('action');
    Route::any('{rest?}', [InvoiceController::class, 'missing'])->where('rest', '.*')->name('missing');
});
