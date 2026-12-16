<?php

namespace Tests\Unit;

use App\Models\AccessProfile;
use App\Models\User;
use App\Support\AccessRights;
use Tests\TestCase;

class AccessProfileTest extends TestCase
{
    public function test_profile_enforces_menu_dependencies_and_admin_only_rights(): void
    {
        $profile = new AccessProfile();
        $profile->base_role = 'VIEWER';
        $profile->permission_overrides = [
            'transactions.view' => false,
            'transactions.export' => true,
            'users.permissions' => true,
            'ceo.view' => true,
            'data.all' => true,
        ];

        $this->assertFalse($profile->allowsPermission('transactions.view'));
        $this->assertFalse($profile->allowsPermission('transactions.export'));
        $this->assertFalse($profile->allowsPermission('users.permissions'));
        $this->assertTrue($profile->allowsPermission('ceo.view'));
        $this->assertTrue($profile->allowsPermission('data.all'));

        $menus = $profile->visibleMenus();
        $this->assertArrayHasKey('ceo.index', $menus);
        $this->assertArrayNotHasKey('transactions.index', $menus);
    }

    public function test_profile_ui_preferences_only_include_explicit_valid_values(): void
    {
        $profile = new AccessProfile();
        $profile->default_theme = 'dark';
        $profile->default_sidebar_collapsed = true;

        $this->assertSame(['theme' => 'dark', 'sidebar_collapsed' => true], $profile->uiPreferences());

        $empty = new AccessProfile();
        $empty->default_theme = null;
        $empty->default_sidebar_collapsed = null;

        $this->assertSame([], $empty->uiPreferences());
    }

    public function test_landing_route_honors_preference_and_falls_back_when_denied(): void
    {
        $user = new User();
        $user->role = 'VIEWER';
        $user->is_active = true;
        $user->permission_overrides = ['ceo.view' => true];
        $user->landing_route = 'ceo.index';

        $this->assertSame('ceo.index', AccessRights::landing($user));

        $user->permission_overrides = ['ceo.view' => false];
        $this->assertSame('dashboard', AccessRights::landing($user));
    }

    public function test_all_new_profile_routes_have_explicit_admin_policy(): void
    {
        foreach (['admin.profiles.store', 'admin.profiles.update', 'admin.profiles.destroy', 'admin.profiles.apply'] as $routeName) {
            $this->assertSame('users.permissions', AccessRights::ROUTES[$routeName] ?? null, "{$routeName} missing policy");
        }
    }

    public function test_default_viewer_allows_only_transactions_view_and_all_data_scope(): void
    {
        $profile = new AccessProfile();
        $profile->name = 'Default_viewer';
        $profile->base_role = 'VIEWER';
        $profile->landing_route = 'transactions.index';
        $profile->permission_overrides = AccessProfile::defaultViewerOverrides();

        $this->assertSame(['transactions.view', 'data.all'], $profile->effectivePermissions());
        $this->assertSame(['transactions.index', 'transactions.supplier-history'], array_keys($profile->visibleMenus()));

        $user = new User();
        $user->role = 'VIEWER';
        $user->is_active = true;
        $user->permission_overrides = $profile->permission_overrides;
        $user->landing_route = $profile->landing_route;

        $this->assertSame('transactions.index', AccessRights::landing($user));
        $this->assertTrue($user->hasAccess('transactions.view'));
        $this->assertTrue($user->canViewAllData());
        $this->assertFalse($user->hasAccess('transactions.export'));
        $this->assertFalse($user->hasAccess('transactions.history'));
        $this->assertFalse($user->hasAccess('transactions.delete'));
        $this->assertFalse($user->hasAccess('reconciliation.review'));
        $this->assertFalse($user->hasAccess('reconciliation.view'));
        $this->assertFalse($user->hasAccess('cash-flow.view'));
        $this->assertFalse($user->hasAccess('bank-files.view'));
        $this->assertFalse($user->hasAccess('dashboard.view'));
    }

    public function test_superuser_role_and_profile_match_khemchand_mali_template(): void
    {
        $user = new User();
        $user->role = \App\Constants\Role::SUPERUSER;
        $user->is_active = true;

        $this->assertTrue($user->isSuperUser());
        $this->assertFalse($user->isAdmin());
        $this->assertTrue($user->canViewAllData());
        $this->assertSame('dashboard', AccessRights::landing($user));

        $profile = new AccessProfile();
        $profile->name = 'Superuser';
        $profile->base_role = \App\Constants\Role::SUPERUSER;
        $profile->landing_route = 'dashboard';
        $profile->permission_overrides = AccessProfile::superuserOverrides();

        $expectedDenied = [
            'transactions.delete',
            'users.view', 'users.create', 'users.update', 'users.delete', 'users.permissions',
            'config.view',
        ];

        foreach (AccessRights::keys() as $key) {
            $expected = ! in_array($key, $expectedDenied, true);
            $this->assertSame($expected, $user->hasAccess($key), "SUPERUSER role mismatch on {$key}");
            $this->assertSame($expected, $profile->allowsPermission($key), "Superuser profile mismatch on {$key}");
        }

        $this->assertSame(
            ['dashboard', 'transactions.index', 'transactions.supplier-history', 'exceptions.index', 'reconciliation.index', 'cash-flow.index', 'ceo.index', 'processing.index', 'bank-files.index', 'upload-preview.show', 'bulk-upload.create', 'exports.index'],
            array_keys($profile->visibleMenus())
        );
    }

    public function test_corporate_role_and_profile_allow_reconciliation_except_bank_mappings(): void
    {
        $this->assertContains(\App\Constants\Role::CORPORATE, \App\Constants\Role::all());

        $user = new User();
        $user->role = \App\Constants\Role::CORPORATE;
        $user->is_active = true;

        $this->assertTrue($user->isCorporate());
        $this->assertFalse($user->isAdmin());
        $this->assertFalse($user->isSuperUser());
        $this->assertTrue($user->canViewAllData());
        $this->assertFalse($user->canManageBankMappings());
        $this->assertSame('transactions.index', AccessRights::landing($user));

        $profile = new AccessProfile();
        $profile->name = 'Corporate';
        $profile->base_role = \App\Constants\Role::CORPORATE;
        $profile->landing_route = 'reconciliation.index';
        $profile->permission_overrides = AccessProfile::corporateOverrides();

        foreach (AccessRights::keys() as $key) {
            $expected = in_array($key, AccessRights::CORPORATE_ALLOWED, true);
            $this->assertSame($expected, $user->hasAccess($key), "CORPORATE role mismatch on {$key}");
            $this->assertSame($expected, $profile->allowsPermission($key), "Corporate profile mismatch on {$key}");
        }

        $this->assertFalse($user->hasAccess('reconciliation.mapping'));
        $this->assertSame(
            ['transactions.index', 'transactions.supplier-history', 'reconciliation.index'],
            array_keys($profile->visibleMenus())
        );

        // Even with an explicit override, CORPORATE can never add/import/delete bank mappings
        $user->permission_overrides = ['reconciliation.mapping' => true];
        $this->assertFalse($user->canManageBankMappings());
    }
}
