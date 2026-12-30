<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Support\ServiceProvider;

final class InvoiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'devInvoice');
    }

    public function boot(): void
    {
        if (config('devInvoice.enabled') !== true) {
            return;
        }
        $this->app->bind(ApprovalVerificationProvider::class, config('devInvoice.otp') ? OtpVerificationProvider::class : NoOtpDevProvider::class);
        $this->loadViewsFrom(__DIR__.'/Views', 'devInvoice');
        $this->loadRoutesFrom(__DIR__.'/routes.php');
    }
}
