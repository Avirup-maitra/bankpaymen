<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('bank:process-files')
    ->everyFifteenMinutes()
    ->name('bank-file-processor')
    ->description('Scan ICICI/SBI watched folders and queue new bank files')
    ->withoutOverlapping(5)
    ->onFailure(function () {
        Log::channel('bank_processing')->error('bank:process-files command failed');
    })
    ->onSuccess(function () {
        Log::channel('bank_processing')->debug('bank:process-files command executed successfully');
    });

Schedule::command('export:transactions --type=today')
    ->everyThreeHours()
    ->name('export-today-transactions')
    ->description('Export today transactions')
    ->withoutOverlapping(5)
    ->onFailure(function () {
        Log::channel('bank_processing')->error('export:transactions --type=today command failed');
    })
    ->onSuccess(function () {
        Log::channel('bank_processing')->info('Today transactions exported successfully');
    });

Schedule::command('cash-flow:process-inbox')
    ->everyFifteenMinutes()
    ->name('cash-flow-inbox-processor')
    ->description('Scan Oracle / cash-flow inbox folder and import pending jobs, consolidated feeds or baselines')
    ->withoutOverlapping(10);

Schedule::command('cash-flow:sync-incremental --skip-inbox')
    ->dailyAt('01:30')
    ->name('cash-flow-incremental-sync')
    ->description('Run automated Oracle REST incremental delta pull and refresh daily job priority queues')
    ->withoutOverlapping(15);

Schedule::command('statements:process-inbox')
    ->everyFifteenMinutes()
    ->name('statements-inbox-processor')
    ->description('Scan ICICI/SBI bank statement inbox folders and submit Auto-BRS matching')
    ->withoutOverlapping(10);

Schedule::command('reconciliation:process-erp-inbox')
    ->everyFifteenMinutes()
    ->name('erp-brs-inbox-processor')
    ->description('Scan ERP account master and cash-book inbox folders for automated BRS')
    ->withoutOverlapping(10);

Schedule::command('brs:auto-run --export')
    ->dailyAt('06:30')
    ->name('daily-auto-brs-pipeline')
    ->description('Execute end-to-end Auto-BRS reconciliation, proof calculation, and outbox export')
    ->withoutOverlapping(30);

Schedule::command('exports:prune-outbox --days=14')
    ->dailyAt('04:00')
    ->name('prune-scheduled-export-outbox')
    ->description('Prune scheduled transactions_today_*.xlsx outbox exports older than 14 days')
    ->withoutOverlapping(10);

Schedule::command('app:backup-data --retention=14')
    ->dailyAt('02:30')
    ->name('daily-application-backup')
    ->description('Create MySQL or SQLite database backup and private uploads archive in storage/app/backups')
    ->withoutOverlapping(30)
    ->onFailure(function () {
        Log::channel('bank_processing')->error('app:backup-data command failed');
    });
