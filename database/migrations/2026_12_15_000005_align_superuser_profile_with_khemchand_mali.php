<?php

use App\Models\AccessProfile;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $attributes = [
            'description' => 'Matches Khemchand Mali operational permissions: full access across all payment data except Users & rights, Configuration, and Delete response records.',
            'base_role' => 'SUPERUSER',
            'permission_overrides' => AccessProfile::superuserOverrides(),
            'landing_route' => 'dashboard',
            'default_theme' => null,
            'default_sidebar_collapsed' => null,
            'is_default' => false,
        ];

        $existing = AccessProfile::where('name', 'Superuser')->first();
        if ($existing) {
            $existing->update($attributes);

            return;
        }

        AccessProfile::create(['name' => 'Superuser'] + $attributes);
    }

    public function down(): void
    {
        $existing = AccessProfile::where('name', 'Superuser')->first();
        if ($existing) {
            $existing->update([
                'permission_overrides' => [],
            ]);
        }
    }
};
