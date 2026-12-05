<?php

namespace App\Providers;

use App\Models\User;
use App\Support\AccessRights;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach (AccessRights::keys() as $right) {
            Gate::define($right, fn (User $user) => $user->hasAccess($right));
        }
        foreach (['upload-bank-file' => 'uploads.create', 'bulk-upload-bank-files' => 'uploads.view', 'manage-users' => 'users.view', 'config-system' => 'config.view', 'delete-transactions' => 'transactions.delete', 'reprocess-file' => 'bank-files.retry', 'view-dashboard' => 'dashboard.view'] as $alias => $right) {
            Gate::define($alias, fn (User $user) => $user->hasAccess($right));
        }
        Gate::define('operate-payments', fn (User $user) => collect(['exceptions.update', 'reconciliation.mapping', 'reconciliation.import', 'reconciliation.run', 'reconciliation.review'])->contains(fn ($right) => $user->hasAccess($right)));
    }
}
