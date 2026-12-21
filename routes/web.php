<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\BankFileController;
use App\Http\Controllers\BankTransactionController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\ExportController;

Route::get('/', function () {
    return redirect()->route('login');
})->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::prefix('/management')->name('ceo.')->group(function () {
        Route::get('/', [\App\Http\Controllers\CeoExecutiveController::class, 'index'])->name('index');
        Route::get('/search', [\App\Http\Controllers\CeoExecutiveController::class, 'search'])->name('search');
        Route::get('/export', [\App\Http\Controllers\CeoExecutiveController::class, 'portfolioExport'])->name('export-portfolio');
        Route::get('/jobs/{job}', [\App\Http\Controllers\CeoExecutiveController::class, 'job'])->where('job', '[A-Za-z0-9_-]+')->name('job');
        Route::get('/jobs/{job}/export', [\App\Http\Controllers\CeoExecutiveController::class, 'export'])->where('job', '[A-Za-z0-9_-]+')->name('export');
    });

    Route::get('/cash-flow', [\App\Http\Controllers\JobCashFlowController::class, 'index'])->name('cash-flow.index');
    Route::post('/cash-flow', [\App\Http\Controllers\JobCashFlowController::class, 'store'])->name('cash-flow.store');
    Route::post('/cash-flow/batch', [\App\Http\Controllers\JobCashFlowController::class, 'storeBatch'])->name('cash-flow.batch');
    Route::post('/cash-flow/consolidated', [\App\Http\Controllers\JobCashFlowController::class, 'storeConsolidated'])->name('cash-flow.consolidated');
    Route::post('/cash-flow/baselines', [\App\Http\Controllers\JobCashFlowController::class, 'storeBaselines'])->name('cash-flow.baselines');
    Route::get('/cash-flow/sbu-mappings', [\App\Http\Controllers\JobCashFlowController::class, 'sbuIndex'])->name('cash-flow.sbu.index');
    Route::post('/cash-flow/sbu-mappings', [\App\Http\Controllers\JobCashFlowController::class, 'sbuStore'])->name('cash-flow.sbu.store');
    Route::post('/cash-flow/sbu-mappings/import', [\App\Http\Controllers\JobCashFlowController::class, 'sbuImport'])->name('cash-flow.sbu.import');
    Route::get('/cash-flow/incremental', [\App\Http\Controllers\JobCashFlowController::class, 'incrementalIndex'])->name('cash-flow.incremental.index');
    Route::post('/cash-flow/incremental/delta', [\App\Http\Controllers\JobCashFlowController::class, 'incrementalDelta'])->name('cash-flow.incremental.delta');
    Route::post('/cash-flow/incremental/priorities', [\App\Http\Controllers\JobCashFlowController::class, 'incrementalRecompute'])->name('cash-flow.incremental.recompute');
    Route::post('/cash-flow/incremental/sync-now', [\App\Http\Controllers\JobCashFlowController::class, 'incrementalSyncNow'])->name('cash-flow.incremental.sync-now');
    Route::get('/cash-flow/incremental/priority-jobs', [\App\Http\Controllers\JobCashFlowController::class, 'incrementalPriorityExport'])->name('cash-flow.incremental.priorities');
    Route::get('/cash-flow/templates/{kind}', [\App\Http\Controllers\JobCashFlowController::class, 'template'])->where('kind', 'consolidated|baseline|sbu|delta')->name('cash-flow.template');
    Route::post('/cash-flow/sync-links', [\App\Http\Controllers\JobCashFlowController::class, 'syncLinks'])->name('cash-flow.sync-links');
    Route::get('/cash-flow/search', [\App\Http\Controllers\JobCashFlowController::class, 'search'])->name('cash-flow.search');
    Route::get('/cash-flow/updates', [\App\Http\Controllers\JobCashFlowController::class, 'updates'])->name('cash-flow.updates');
    Route::get('/cash-flow/jobs/{job}', [\App\Http\Controllers\JobCashFlowController::class, 'job'])->where('job', '[A-Za-z0-9_-]+')->name('cash-flow.job');
    Route::post('/cash-flow/jobs/{job}', [\App\Http\Controllers\JobCashFlowController::class, 'store'])->where('job', '[A-Za-z0-9_-]+')->name('cash-flow.job.store');
    Route::post('/cash-flow/jobs/{job}/profile', [\App\Http\Controllers\JobCashFlowController::class, 'saveProfile'])->where('job', '[A-Za-z0-9_-]+')->name('cash-flow.job.profile');
    Route::get('/cash-flow/jobs/{job}/updates', [\App\Http\Controllers\JobCashFlowController::class, 'updates'])->where('job', '[A-Za-z0-9_-]+')->name('cash-flow.job.updates');
    Route::get('/cash-flow/{report}', [\App\Http\Controllers\JobCashFlowController::class, 'show'])->name('cash-flow.show');
    Route::delete('/cash-flow/{report}', [\App\Http\Controllers\JobCashFlowController::class, 'destroy'])->name('cash-flow.destroy');
    Route::get('/cash-flow/{report}/export', [\App\Http\Controllers\JobCashFlowController::class, 'export'])->name('cash-flow.export');
    Route::get('/cash-flow/{report}/original', [\App\Http\Controllers\JobCashFlowController::class, 'download'])->name('cash-flow.download');
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/exceptions', [\App\Http\Controllers\OperationsController::class, 'exceptions'])->name('exceptions.index');
    Route::post('/exceptions/{type}/{id}', [\App\Http\Controllers\OperationsController::class, 'resolve'])->name('exceptions.update');
    Route::post('/bank-files/{bankFile}/retry', [\App\Http\Controllers\OperationsController::class, 'retry'])->name('bank-files.retry');
    Route::get('/processing', [\App\Http\Controllers\OperationsController::class, 'processing'])->name('processing.index');
    Route::get('/transactions/{bankTransaction}/history', [\App\Http\Controllers\OperationsController::class, 'history'])->name('transactions.history');
    Route::post('/saved-views', [\App\Http\Controllers\OperationsController::class, 'saveView'])->name('saved-views.store');
    Route::delete('/saved-views/{id}', [\App\Http\Controllers\OperationsController::class, 'deleteView'])->name('saved-views.destroy');
    Route::get('/reconciliation/sample/{kind}', [\App\Http\Controllers\ErpReconciliationController::class, 'template'])->name('reconciliation.sample');
    Route::post('/reconciliation/mappings', [\App\Http\Controllers\ErpReconciliationController::class, 'storeMapping'])->name('reconciliation.mappings.store');
    Route::delete('/reconciliation/mappings/{mapping}', [\App\Http\Controllers\ErpReconciliationController::class, 'destroyMapping'])->name('reconciliation.mappings.destroy');
    Route::post('/reconciliation/import/{kind}', [\App\Http\Controllers\ErpReconciliationController::class, 'upload'])->name('reconciliation.import');
    Route::get('/reconciliation', [\App\Http\Controllers\OperationsController::class, 'reconciliation'])->name('reconciliation.index');
    Route::get('/reconciliation/brs', [\App\Http\Controllers\DirectBrsController::class, 'index'])->name('brs.index');
    Route::post('/reconciliation/brs/preflight', [\App\Http\Controllers\DirectBrsController::class, 'preflight'])->name('brs.preflight');
    Route::post('/reconciliation/brs/upload-and-run', [\App\Http\Controllers\DirectBrsController::class, 'uploadAndRun'])->name('brs.upload-run');
    Route::post('/reconciliation/brs/run', [\App\Http\Controllers\DirectBrsController::class, 'runPair'])->name('brs.run');
    Route::get('/reconciliation/brs/{session}', [\App\Http\Controllers\DirectBrsController::class, 'show'])->name('brs.show');
    Route::post('/reconciliation/brs/{session}/resolve', [\App\Http\Controllers\DirectBrsController::class, 'resolve'])->name('brs.resolve');
    Route::post('/reconciliation/brs/{session}/submit-pack', [\App\Http\Controllers\DirectBrsController::class, 'submitPack'])->name('brs.submit-pack');
    Route::post('/reconciliation/brs/{session}/confirm-pack', [\App\Http\Controllers\DirectBrsController::class, 'confirmPack'])->name('brs.confirm-pack');
    Route::post('/reconciliation/brs/{session}/propose', [\App\Http\Controllers\DirectBrsController::class, 'proposeMatches'])->name('brs.propose');
    Route::post('/reconciliation/brs/{session}/withdraw-proposals', [\App\Http\Controllers\DirectBrsController::class, 'withdrawProposals'])->name('brs.withdraw-proposals');
    Route::post('/reconciliation/brs/{session}/confirm-proposals', [\App\Http\Controllers\DirectBrsController::class, 'confirmProposals'])->name('brs.confirm-proposals');
    Route::post('/reconciliation/brs/{session}/manual-match', [\App\Http\Controllers\DirectBrsController::class, 'manualMatch'])->name('brs.manual-match');
    Route::post('/reconciliation/brs/{session}/manual-match-batch', [\App\Http\Controllers\DirectBrsController::class, 'manualMatchBatch'])->name('brs.manual-match-batch');
    Route::post('/reconciliation/brs/{session}/carry-forward-manual', [\App\Http\Controllers\DirectBrsController::class, 'carryForwardManual'])->name('brs.carry-forward');
    Route::post('/reconciliation/brs/{session}/unmatch', [\App\Http\Controllers\DirectBrsController::class, 'unmatchManual'])->name('brs.unmatch');
    Route::post('/reconciliation/brs/{session}/approve-review', [\App\Http\Controllers\DirectBrsController::class, 'approveReview'])->name('brs.approve-review');
    Route::post('/reconciliation/brs/{session}/approve-all', [\App\Http\Controllers\DirectBrsController::class, 'approveAllReady'])->name('brs.approve-all');
    Route::post('/reconciliation/brs/{session}/close-status', [\App\Http\Controllers\DirectBrsController::class, 'transitionCloseStatus'])->name('brs.close-status');
    Route::post('/reconciliation/brs/{session}/raise-bounces', [\App\Http\Controllers\DirectBrsController::class, 'raiseBounces'])->name('brs.raise-bounces');
    Route::get('/reconciliation/banks', [\App\Http\Controllers\DirectBrsController::class, 'banks'])->name('brs.banks');
    Route::get('/reconciliation/brs/{session}/export', [\App\Http\Controllers\DirectBrsController::class, 'export'])->name('brs.export');
    Route::get('/reconciliation/brs/{session}/export-sheet', [\App\Http\Controllers\DirectBrsController::class, 'exportSheet'])->name('brs.export-sheet');
    Route::get('/reconciliation/brs/{session}/print', [\App\Http\Controllers\DirectBrsController::class, 'printSection'])->name('brs.print');
    Route::get('/reconciliation/export-brs', [\App\Http\Controllers\OperationsController::class, 'exportBrsPack'])->name('reconciliation.export-brs');
    Route::get('/reconciliation/statements', [\App\Http\Controllers\BankStatementController::class, 'index'])->name('statements.index');
    Route::post('/reconciliation/statements', [\App\Http\Controllers\BankStatementController::class, 'store'])->name('statements.store');
    Route::get('/reconciliation/statements/sample', [\App\Http\Controllers\BankStatementController::class, 'sample'])->name('statements.sample');
    Route::get('/reconciliation/statements/{statement}', [\App\Http\Controllers\BankStatementController::class, 'show'])->name('statements.show');
    Route::post('/reconciliation/statements/{statement}/approve', [\App\Http\Controllers\BankStatementController::class, 'approve'])->name('statements.approve');
    Route::post('/reconciliation/statements/{statement}/run', [\App\Http\Controllers\BankStatementController::class, 'run'])->name('statements.run');
    Route::post('/reconciliation/statements/{statement}/supersede', [\App\Http\Controllers\BankStatementController::class, 'supersede'])->name('statements.supersede');
    Route::get('/reconciliation/statements/{statement}/export', [\App\Http\Controllers\BankStatementController::class, 'export'])->name('statements.export');
    Route::get('/reconciliation/statements/{statement}/export-oracle-ce', [\App\Http\Controllers\BankStatementController::class, 'exportOracleCe'])->name('statements.export-oracle-ce');
    Route::get('/reconciliation/statements/{statement}/export-gl-pack', [\App\Http\Controllers\BankStatementController::class, 'exportGlPack'])->name('statements.export-gl-pack');
    Route::get('/reconciliation/statements/{statement}/export-brs-proof', [\App\Http\Controllers\BankStatementController::class, 'exportBrsProof'])->name('statements.export-brs-proof');
    Route::post('/reconciliation/statement-lines/{line}/review', [\App\Http\Controllers\BankStatementController::class, 'review'])->name('statements.review');
    Route::get('/reconciliation/template', [\App\Http\Controllers\OperationsController::class, 'registerTemplate'])->name('reconciliation.template');
    Route::post('/reconciliation/register', [\App\Http\Controllers\OperationsController::class, 'registerUpload'])->name('reconciliation.upload');
    Route::post('/reconciliation/run', [\App\Http\Controllers\OperationsController::class, 'reconcile'])->name('reconciliation.run');
    Route::post('/reconciliation/{payment}/review', [\App\Http\Controllers\OperationsController::class, 'reviewExpected'])->name('reconciliation.review');
    Route::get('/exports', [\App\Http\Controllers\OperationsController::class, 'exports'])->name('exports.index');
    Route::get('/exports/{export}/download', [\App\Http\Controllers\OperationsController::class, 'downloadExport'])->name('exports.download');
    Route::middleware([])->group(function(){
        Route::get('/upload-preview', [\App\Http\Controllers\UploadPreviewController::class, 'show'])->name('upload-preview.show');
        Route::post('/upload-preview', [\App\Http\Controllers\UploadPreviewController::class, 'inspect'])->name('upload-preview.inspect');
    });


    // Bank Files
    Route::get('/bank-files', [BankFileController::class, 'index'])->name('bank-files.index');

    // Bulk Upload - superadmin only
    Route::middleware([])->group(function () {
        Route::get('/bulk-upload/files', [BankFileController::class, 'create'])->name('bulk-upload.create');
        Route::post('/bulk-upload/files', [BankFileController::class, 'store'])->name('bulk-upload.store');
        Route::post('/bulk-upload/worker-access', [BankFileController::class, 'repairWorkerAccess'])
            ->middleware(['can:reprocess-file', 'throttle:3,1'])->name('bulk-upload.worker-access');
        Route::get('/bulk-upload/monitor', [BankFileController::class, 'bulkIndex'])->name('bulk-upload.index');
        Route::get('/bulk-upload/summary', [BankFileController::class, 'summary'])->name('bank-files.summary');
    });

    // Parameterized route for individual bank files
    Route::get('/bank-files/{bankFile}', [BankFileController::class, 'show'])->name('bank-files.show');

    // Downloads
    Route::get('/bank-files/{bankFile}/rejects', [BankFileController::class, 'downloadRejects'])->name('bank-files.download-rejects');
    Route::get('/bank-files/{bankFile}/error-summary', [BankFileController::class, 'downloadErrorSummary'])->name('bank-files.download-error-summary');
    
    // Transactions
    Route::get('/transactions', [BankTransactionController::class, 'index'])->name('transactions.index');
    Route::get('/transactions/export', [BankTransactionController::class, 'export'])->name('transactions.export');
    Route::get('/transactions/supplier-history', [\App\Http\Controllers\SupplierPaymentHistoryController::class, 'index'])->name('transactions.supplier-history');
    Route::get('/transactions/supplier-history/export', [\App\Http\Controllers\SupplierPaymentHistoryController::class, 'export'])->name('transactions.supplier-history.export');
    Route::get('/transactions/{bankTransaction}', [BankTransactionController::class, 'show'])->name('transactions.show');
    Route::post('/transactions/{bankTransaction}/job', [BankTransactionController::class, 'assignJob'])->name('transactions.job');
    Route::delete('/transactions/{bankTransaction}', [BankTransactionController::class, 'destroy'])
        ->middleware('can:delete-transactions')
        ->name('transactions.destroy');

    // Exports - Two types: ALL and TODAY
    Route::prefix('/export')->name('export.')->group(function () {
        Route::post('/all', [ExportController::class, 'exportAll'])->name('all');
        Route::post('/today', [ExportController::class, 'exportToday'])->name('today');
        Route::get('/history', [ExportController::class, 'history'])->name('history');
        Route::get('/status/today', [ExportController::class, 'statusToday'])->name('status.today');
        Route::get('/transaction/{id}', [ExportController::class, 'exportTransaction'])->name('transaction');
    });

    Route::middleware(['password.confirm'])->group(function () {
        Route::put('/admin/users/{user}/permissions', [\App\Http\Controllers\AdminController::class, 'updatePermissions'])->name('admin.users.permissions');
        Route::post('/admin/users/{user}/mfa-reset', [\App\Http\Controllers\AdminController::class, 'resetUserMfa'])->name('admin.users.mfa-reset');
        Route::post('/admin/users/{user}/apply-profile', [\App\Http\Controllers\AdminController::class, 'applyProfile'])->name('admin.profiles.apply');
        Route::post('/admin/access-profiles', [\App\Http\Controllers\AdminController::class, 'storeProfile'])->name('admin.profiles.store');
        Route::put('/admin/access-profiles/{profile}', [\App\Http\Controllers\AdminController::class, 'updateProfile'])->name('admin.profiles.update');
        Route::delete('/admin/access-profiles/{profile}', [\App\Http\Controllers\AdminController::class, 'destroyProfile'])->name('admin.profiles.destroy');
    });

    // Admin
    Route::middleware(['can:users.permissions'])->group(function () {
        Route::get('/admin/audit-logs', [\App\Http\Controllers\AdminAuditController::class, 'auditLogs'])->name('admin.audit-logs');
        Route::get('/admin/audit-logs/export', [\App\Http\Controllers\AdminAuditController::class, 'exportAuditLogs'])->name('admin.audit-logs.export');
    });

    Route::middleware(['can:manage-users'])->group(function () {
        Route::get('/admin/users', [AdminController::class, 'users'])->name('admin.users');
        Route::get('/admin/users/export', [AdminController::class, 'exportUsers'])->name('admin.users.export');
        Route::post('/admin/users', [AdminController::class, 'storeUser'])->name('admin.users.store');
        Route::get('/admin/users/bulk-template', [AdminController::class, 'bulkTemplate'])->name('admin.users.bulk-template');
        Route::get('/admin/users/bulk-credentials/{token}', [AdminController::class, 'downloadBulkCredentials'])->name('admin.users.bulk-credentials');
        Route::post('/admin/users/bulk-import', [AdminController::class, 'bulkImport'])->name('admin.users.bulk-import');
        Route::put('/admin/users/{user}', [AdminController::class, 'updateUser'])->name('admin.users.update');
        Route::delete('/admin/users/{user}', [AdminController::class, 'destroyUser'])->middleware('password.confirm')->name('admin.users.destroy');
    });

    Route::middleware(['can:config-system'])->group(function () {
        Route::get('/admin/config', [AdminController::class, 'config'])->name('admin.config');
        Route::get('/admin/ops-health', [\App\Http\Controllers\AdminAuditController::class, 'opsHealth'])->name('admin.ops-health');
        Route::post('/admin/config', [AdminController::class, 'updateConfig'])->name('admin.config.update');
    });

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('/profile/sessions/revoke-others', [ProfileController::class, 'revokeOtherSessions'])->name('profile.sessions.revoke');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Self-service TOTP Two-Factor Authentication
    Route::get('/mfa/challenge', [\App\Http\Controllers\Auth\MfaController::class, 'challenge'])->name('mfa.challenge');
    Route::post('/mfa/challenge', [\App\Http\Controllers\Auth\MfaController::class, 'verify'])->middleware('throttle:10,1')->name('mfa.verify');
    Route::post('/profile/mfa/setup', [\App\Http\Controllers\Auth\MfaController::class, 'setup'])->name('mfa.setup');
    Route::post('/profile/mfa/confirm', [\App\Http\Controllers\Auth\MfaController::class, 'confirm'])->name('mfa.confirm');
    Route::post('/profile/mfa/recovery-codes', [\App\Http\Controllers\Auth\MfaController::class, 'regenerateRecoveryCodes'])->name('mfa.recovery.regenerate');
    Route::delete('/profile/mfa', [\App\Http\Controllers\Auth\MfaController::class, 'disable'])->name('mfa.disable');
});

// API Routes for bulk uploads
Route::middleware(['auth', 'verified'])->prefix('/api')->group(function () {
    Route::get('/bank-files/bulk-stats', [BankFileController::class, 'bulkUploadStats'])->name('api.bulk-upload-stats');
});

require __DIR__.'/auth.php';
