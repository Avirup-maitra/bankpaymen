<?php

namespace App\Models;

use App\Support\AccessRights;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccessProfile extends Model
{
    protected $fillable = [
        'name',
        'description',
        'base_role',
        'permission_overrides',
        'landing_route',
        'default_theme',
        'default_sidebar_collapsed',
        'is_default',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'permission_overrides' => 'array',
            'default_sidebar_collapsed' => 'boolean',
            'is_default' => 'boolean',
        ];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'access_profile_id');
    }

    public static function defaultForNewUsers(): ?self
    {
        return static::where('is_default', true)->first();
    }

    /**
     * Strict read-only permission map for the Default_viewer profile:
     * Transactions list/detail and Supplier payment history view only (across all data).
     *
     * @return array<string, bool>
     */
    public static function defaultViewerOverrides(): array
    {
        $overrides = array_fill_keys(AccessRights::keys(), false);
        $overrides['transactions.view'] = true;
        $overrides['data.all'] = true;

        return $overrides;
    }

    /**
     * Explicit permission map for the Superuser profile, matching the
     * Khemchand Mali operational template (all rights except users.*, config.view,
     * and transactions.delete).
     *
     * @return array<string, bool>
     */
    public static function superuserOverrides(): array
    {
        $denied = AccessRights::SUPERUSER_DENIED;
        $overrides = [];
        foreach (AccessRights::keys() as $key) {
            $overrides[$key] = ! in_array($key, $denied, true);
        }

        return $overrides;
    }

    /**
     * Explicit permission map for the Corporate profile:
     * Default_viewer access (Transactions + Supplier payment history across all data)
     * plus full Reconciliation module access EXCEPT bank account mappings.
     *
     * @return array<string, bool>
     */
    public static function corporateOverrides(): array
    {
        $allowed = AccessRights::CORPORATE_ALLOWED;
        $overrides = [];
        foreach (AccessRights::keys() as $key) {
            $overrides[$key] = in_array($key, $allowed, true);
        }

        return $overrides;
    }

    /**
     * Evaluate whether a permission key is effectively allowed by this profile,
     * applying the same role and dependency rules as User::hasAccess().
     */
    public function allowsPermission(string $right): bool
    {
        if (! in_array($right, AccessRights::keys(), true)) {
            return false;
        }
        if ($right === 'users.permissions' && $this->base_role !== 'ADMIN') {
            return false;
        }
        $overrides = $this->permission_overrides ?? [];
        $allowed = array_key_exists($right, $overrides)
            ? $overrides[$right] === true
            : in_array($right, AccessRights::defaults($this->base_role), true);
        if (! $allowed) {
            return false;
        }
        foreach (AccessRights::dependencies($right) as $parent) {
            if (! $this->allowsPermission($parent)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    public function effectivePermissions(): array
    {
        return array_values(array_filter(
            AccessRights::keys(),
            fn (string $key) => $this->allowsPermission($key)
        ));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public function visibleMenus(): array
    {
        return array_filter(
            AccessRights::MENUS,
            fn (array $menu) => $this->allowsPermission($menu[2])
        );
    }

    /**
     * @return array{theme?: string, sidebar_collapsed?: bool}
     */
    public function uiPreferences(): array
    {
        $prefs = [];
        if (in_array($this->default_theme, ['light', 'dark'], true)) {
            $prefs['theme'] = $this->default_theme;
        }
        if ($this->default_sidebar_collapsed !== null) {
            $prefs['sidebar_collapsed'] = (bool) $this->default_sidebar_collapsed;
        }

        return $prefs;
    }

    public function applyToUser(User $user, ?string $landingRouteOverride = null): void
    {
        $user->forceFill([
            'role' => $this->base_role,
            'access_profile_id' => $this->id,
            'permission_overrides' => $this->permission_overrides ?? [],
            'landing_route' => $landingRouteOverride ?: $this->landing_route,
            'ui_preferences' => $this->uiPreferences(),
        ])->save();
    }
}
