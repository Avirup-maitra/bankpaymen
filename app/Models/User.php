<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Constants\Role;
use App\Support\AccessRights;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    protected $attributes = ['is_active' => true, 'role' => 'VIEWER'];

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'employee_no',
        'password',
        'role',
        'is_active',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'mfa_secret',
        'mfa_recovery_codes',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'password_changed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'session_version' => 'integer',
            'mfa_enabled' => 'boolean',
            'mfa_secret' => 'encrypted',
            'mfa_recovery_codes' => 'encrypted:array',
            'mfa_confirmed_at' => 'datetime',
            'inactive_locked_at' => 'datetime',
            'permission_overrides' => 'array',
            'ui_preferences' => 'array',
        ];
    }

    public function requiresMfaEnrollment(): bool
    {
        return (bool) config('auth.mfa_require_privileged', false)
            && ! $this->mfa_enabled
            && in_array($this->role, [Role::ADMIN, Role::SUPERUSER], true);
    }

    public function accessProfile(): BelongsTo
    {
        return $this->belongsTo(AccessProfile::class, 'access_profile_id');
    }

    public function hasAccess(string $right): bool
    {
        if (! $this->is_active || ! in_array($right, AccessRights::keys(), true)) {
            return false;
        }
        if ($right === 'users.permissions' && $this->role !== 'ADMIN') {
            return false;
        }
        $overrides = $this->permission_overrides ?? [];
        $allowed = array_key_exists($right, $overrides) ? $overrides[$right] === true : in_array($right, AccessRights::defaults($this->role), true);
        if (! $allowed) {
            return false;
        }
        foreach (AccessRights::dependencies($right) as $parent) {
            if (! $this->hasAccess($parent)) {
                return false;
            }
        }

        return true;
    }

    public function canViewAllData(): bool
    {
        return $this->hasAccess('data.all');
    }

    public const BULK_UPLOAD_SUPERADMIN_EMAIL = 'avirup.maitra@bridgeroof.co.in';

    public function isAdmin(): bool
    {
        return $this->is_active && $this->role === Role::ADMIN;
    }

    public function isSuperUser(): bool
    {
        return $this->is_active && $this->role === Role::SUPERUSER;
    }

    public function canUseAdvancedBrs(): bool
    {
        return $this->isAdmin() || $this->isSuperUser();
    }

    public function isCorporate(): bool
    {
        return $this->is_active && $this->role === Role::CORPORATE;
    }

    public function canManageBankMappings(): bool
    {
        return $this->is_active
            && in_array($this->role, [Role::ADMIN, Role::SUPERUSER], true)
            && $this->hasAccess('reconciliation.mapping');
    }

    public function isBulkUploadSuperAdmin(): bool
    {
        return $this->isAdmin();
    }

    public function isUploader(): bool
    {
        return $this->role === Role::UPLOADER;
    }

    public function isViewer(): bool
    {
        return $this->role === Role::VIEWER;
    }
}
