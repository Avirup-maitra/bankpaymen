<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Constants\Role;
use App\Support\AccessRights;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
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
            'permission_overrides' => 'array',
        ];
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
