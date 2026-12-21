<?php

namespace App\Support;

use App\Models\User;

class AccessRights
{
    public const SUPERUSER_DENIED = [
        'transactions.delete',
        'users.view',
        'users.create',
        'users.update',
        'users.delete',
        'users.permissions',
        'config.view',
    ];

    public const CORPORATE_ALLOWED = [
        'transactions.view',
        'data.all',
        'reconciliation.view',
        'reconciliation.templates',
        'reconciliation.import',
        'reconciliation.statements',
        'reconciliation.run',
        'reconciliation.review',
        'reconciliation.approve',
        'reconciliation.export',
    ];

    public const GROUPS = [
        'Overview' => ['dashboard.view' => 'View dashboard', 'dashboard.save' => 'Save and remove own filter views'],
        'Transactions' => ['transactions.view' => 'View transactions', 'transactions.export' => 'Export filtered data / individual response', 'transactions.history' => 'View payment history', 'transactions.delete' => 'Delete response records'],
        'Exceptions' => ['exceptions.view' => 'View exception centre', 'exceptions.update' => 'Assign and update cases'],
        'Reconciliation' => ['reconciliation.view' => 'View reconciliation and mappings', 'reconciliation.templates' => 'Download templates', 'reconciliation.mapping' => 'Manage account master (ADMIN/SUPERUSER only)', 'reconciliation.import' => 'Import cash books / registers', 'reconciliation.run' => 'Run matching', 'reconciliation.review' => 'Add review notes'],
        'Bank statement reconciliation' => ['reconciliation.statements' => 'Import bank statements', 'reconciliation.approve' => 'Approve reviewed statement candidates', 'reconciliation.export' => 'Export statement reconciliation results'],
        'Job cash flow' => ['cash-flow.view' => 'View job cash-flow reports', 'cash-flow.import' => 'Import ERP cash-flow workbooks', 'cash-flow.export' => 'Export cash-flow entries', 'cash-flow.download' => 'Download original cash-flow workbooks'],
        'Management Dashboard' => ['ceo.view' => 'View Management Dashboard', 'ceo.export' => 'Export Management Dashboard job brief CSV'],
        'Processing' => ['processing.view' => 'View processing monitor'],
        'Bank files' => ['bank-files.view' => 'View bank files and upload monitor', 'bank-files.download' => 'Download rejects / error summaries', 'bank-files.retry' => 'Retry failed files'],
        'Uploads' => ['uploads.view' => 'Open bulk upload', 'uploads.create' => 'Submit bank response files', 'preview.view' => 'Open upload preview', 'preview.inspect' => 'Inspect preview file'],
        'Global exports' => ['exports.view' => 'View global export history', 'exports.create' => 'Generate global exports', 'exports.download' => 'Download global exports'],
        'Users' => ['users.view' => 'View user list', 'users.create' => 'Create users', 'users.update' => 'Edit roles, active status and reset passwords', 'users.delete' => 'Delete other users', 'users.permissions' => 'Manage access rights (administrators only)'],
        'Configuration' => ['config.view' => 'View system configuration'],
        'Data scope' => ['data.all' => 'Access all users’ payment data (otherwise own records only)'],
    ];

    public const ROUTES = [
        'ceo.index' => 'ceo.view', 'ceo.search' => 'ceo.view', 'ceo.job' => 'ceo.view', 'ceo.export' => 'ceo.export', 'ceo.export-portfolio' => 'ceo.export',
        'cash-flow.job' => 'cash-flow.view', 'cash-flow.job.store' => 'cash-flow.import', 'cash-flow.job.profile' => 'cash-flow.import', 'cash-flow.sync-links' => 'cash-flow.import', 'cash-flow.batch' => 'cash-flow.import', 'cash-flow.consolidated' => 'cash-flow.import', 'cash-flow.baselines' => 'cash-flow.import', 'cash-flow.template' => 'cash-flow.view', 'cash-flow.sbu.index' => 'cash-flow.view', 'cash-flow.sbu.store' => 'cash-flow.import', 'cash-flow.sbu.import' => 'cash-flow.import', 'cash-flow.incremental.index' => 'cash-flow.view', 'cash-flow.incremental.delta' => 'cash-flow.import', 'cash-flow.incremental.recompute' => 'cash-flow.import', 'cash-flow.incremental.sync-now' => 'cash-flow.import', 'cash-flow.incremental.priorities' => 'cash-flow.export', 'cash-flow.updates' => 'cash-flow.view', 'cash-flow.job.updates' => 'cash-flow.view', 'cash-flow.destroy' => 'cash-flow.import',
        'cash-flow.index' => 'cash-flow.view', 'cash-flow.search' => 'cash-flow.view', 'cash-flow.show' => 'cash-flow.view', 'cash-flow.store' => 'cash-flow.import', 'cash-flow.export' => 'cash-flow.export', 'cash-flow.download' => 'cash-flow.download',
        'statements.index' => 'reconciliation.view', 'statements.show' => 'reconciliation.view', 'statements.store' => 'reconciliation.statements', 'statements.run' => 'reconciliation.run', 'statements.supersede' => 'reconciliation.statements', 'statements.review' => 'reconciliation.review', 'statements.approve' => 'reconciliation.approve', 'statements.export' => 'reconciliation.export', 'statements.export-oracle-ce' => 'reconciliation.export', 'statements.export-gl-pack' => 'reconciliation.export', 'statements.export-brs-proof' => 'reconciliation.export', 'statements.sample' => 'reconciliation.templates',
        'dashboard' => 'dashboard.view', 'saved-views.store' => 'dashboard.save', 'saved-views.destroy' => 'dashboard.save',
        'transactions.index' => 'transactions.view', 'transactions.show' => 'transactions.view', 'transactions.export' => 'transactions.export', 'transactions.history' => 'transactions.history', 'transactions.job' => 'reconciliation.review', 'transactions.destroy' => 'transactions.delete',
        'transactions.supplier-history' => 'transactions.view', 'transactions.supplier-history.export' => 'transactions.export',
        'exceptions.index' => 'exceptions.view', 'exceptions.update' => 'exceptions.update', 'processing.index' => 'processing.view',
        'reconciliation.index' => 'reconciliation.view', 'reconciliation.export-brs' => 'reconciliation.export', 'reconciliation.template' => 'reconciliation.templates', 'reconciliation.sample' => 'reconciliation.templates', 'reconciliation.mappings.store' => 'reconciliation.mapping', 'reconciliation.mappings.destroy' => 'reconciliation.mapping', 'reconciliation.upload' => 'reconciliation.import', 'reconciliation.run' => 'reconciliation.run', 'reconciliation.review' => 'reconciliation.review',
        'brs.submit-pack' => 'reconciliation.run', 'brs.confirm-pack' => 'reconciliation.approve',
        'brs.propose' => 'reconciliation.run', 'brs.withdraw-proposals' => 'reconciliation.run', 'brs.confirm-proposals' => 'reconciliation.approve',
        'brs.index' => 'reconciliation.view', 'brs.banks' => 'reconciliation.view', 'brs.show' => 'reconciliation.view', 'brs.preflight' => 'reconciliation.run', 'brs.upload-run' => 'reconciliation.run', 'brs.run' => 'reconciliation.run', 'brs.resolve' => 'reconciliation.review', 'brs.manual-match' => 'reconciliation.approve', 'brs.manual-match-batch' => 'reconciliation.approve', 'brs.carry-forward' => 'reconciliation.approve', 'brs.unmatch' => 'reconciliation.approve', 'brs.approve-review' => 'reconciliation.approve', 'brs.approve-all' => 'reconciliation.approve', 'brs.close-status' => 'reconciliation.approve', 'brs.raise-bounces' => 'reconciliation.review', 'brs.export' => 'reconciliation.export', 'brs.export-sheet' => 'reconciliation.export', 'brs.print' => 'reconciliation.export',
        'bank-files.index' => 'bank-files.view', 'bank-files.show' => 'bank-files.view', 'bank-files.download-rejects' => 'bank-files.download', 'bank-files.download-error-summary' => 'bank-files.download', 'bank-files.retry' => 'bank-files.retry',
        'bulk-upload.worker-access' => 'bank-files.retry',
        'bulk-upload.create' => 'uploads.view', 'bulk-upload.store' => 'uploads.create', 'bulk-upload.index' => 'bank-files.view', 'bank-files.summary' => 'bank-files.view', 'api.bulk-upload-stats' => 'bank-files.view',
        'upload-preview.show' => 'preview.view', 'upload-preview.inspect' => 'preview.inspect',
        'exports.index' => 'exports.view', 'exports.download' => 'exports.download', 'export.all' => 'exports.create', 'export.today' => 'exports.create', 'export.history' => 'exports.view', 'export.status.today' => 'exports.view', 'export.transaction' => 'transactions.export',
        'admin.users' => 'users.view', 'admin.users.export' => 'users.view', 'admin.audit-logs' => 'users.permissions', 'admin.audit-logs.export' => 'users.permissions', 'admin.users.store' => 'users.create', 'admin.users.bulk-template' => 'users.create', 'admin.users.bulk-import' => 'users.create', 'admin.users.bulk-credentials' => 'users.create', 'admin.users.update' => 'users.update', 'admin.users.destroy' => 'users.delete', 'admin.users.permissions' => 'users.permissions', 'admin.users.mfa-reset' => 'users.permissions', 'admin.profiles.store' => 'users.permissions', 'admin.profiles.update' => 'users.permissions', 'admin.profiles.destroy' => 'users.permissions', 'admin.profiles.apply' => 'users.permissions', 'admin.config' => 'config.view', 'admin.ops-health' => 'config.view',
    ];

    public const MENUS = [
        'dashboard' => ['OV', 'Overview', 'dashboard.view'], 'transactions.index' => ['TX', 'Transactions', 'transactions.view'], 'transactions.supplier-history' => ['SH', 'Supplier payment history', 'transactions.view'],
        'exceptions.index' => ['EX', 'Exceptions', 'exceptions.view'], 'reconciliation.index' => ['RC', 'Reconciliation', 'reconciliation.view'],
        'cash-flow.index' => ['JC', 'Job cash flow', 'cash-flow.view'],
        'ceo.index' => ['MD', 'Management Dashboard', 'ceo.view'],
        'processing.index' => ['PR', 'Processing', 'processing.view'], 'bank-files.index' => ['BF', 'Bank files', 'bank-files.view'],
        'upload-preview.show' => ['PV', 'Upload preview', 'preview.view'], 'bulk-upload.create' => ['UP', 'Bulk upload', 'uploads.view'],
        'exports.index' => ['XL', 'Exports', 'exports.view'], 'admin.users' => ['US', 'Users & rights', 'users.view'], 'admin.config' => ['CF', 'Configuration', 'config.view'],
    ];

    public static function keys(): array
    {
        return array_keys(array_merge(...array_values(self::GROUPS)));
    }

    public static function defaults(string $role): array
    {
        if ($role === 'ADMIN') {
            return self::keys();
        }
        if ($role === 'SUPERUSER') {
            return array_values(array_filter(
                self::keys(),
                fn (string $key): bool => ! in_array($key, self::SUPERUSER_DENIED, true)
            ));
        }
        if ($role === 'CORPORATE') {
            return self::CORPORATE_ALLOWED;
        }
        $read = ['cash-flow.view', 'cash-flow.export', 'dashboard.view', 'dashboard.save', 'transactions.view', 'transactions.export', 'transactions.history', 'exceptions.view', 'reconciliation.view', 'reconciliation.templates', 'reconciliation.export', 'processing.view', 'bank-files.view', 'bank-files.download'];
        if ($role === 'UPLOADER') {
            return array_merge($read, ['cash-flow.import', 'cash-flow.download', 'exceptions.update', 'reconciliation.import', 'reconciliation.statements', 'reconciliation.run', 'reconciliation.review']);
        }

        return $role === 'VIEWER' ? $read : [];
    }

    public static function dependencies(string $right): array
    {
        $group = explode('.', $right)[0];
        $parents = [];
        if (! in_array($right, ['data.all', $group.'.view'], true)) {
            $parents[] = $group.'.view';
        }
        if ($group === 'exports') {
            $parents[] = 'data.all';
        }

        return $parents;
    }

    /**
     * @return array<string, string>
     */
    public static function landingOptions(): array
    {
        $options = [];
        foreach (self::MENUS as $route => $menu) {
            $options[$route] = $menu[1];
        }
        $options['profile.edit'] = 'Profile';

        return $options;
    }

    public static function landing(User $user): string
    {
        $preferred = $user->landing_route;
        if ($preferred === 'profile.edit' && $user->is_active) {
            return 'profile.edit';
        }
        if ($preferred && isset(self::MENUS[$preferred]) && $user->hasAccess(self::MENUS[$preferred][2])) {
            return $preferred;
        }
        foreach (self::MENUS as $route => $menu) {
            if ($user->hasAccess($menu[2])) {
                return $route;
            }
        }

        return 'profile.edit';
    }
}
