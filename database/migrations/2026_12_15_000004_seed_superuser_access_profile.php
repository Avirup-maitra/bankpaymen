<?php

use App\Models\AccessProfile;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        if (AccessProfile::where('name', 'Superuser')->exists()) {
            return;
        }

        AccessProfile::create([
            'name' => 'Superuser',
            'description' => 'Admin-like operational access across all payment data except Users & rights, Exports, Bulk uploads, Upload preview, Processing, and Configuration.',
            'base_role' => 'SUPERUSER',
            'permission_overrides' => [],
            'landing_route' => 'dashboard',
            'default_theme' => null,
            'default_sidebar_collapsed' => null,
            'is_default' => false,
        ]);
    }

    public function down(): void
    {
        AccessProfile::where('name', 'Superuser')->delete();
    }
};
