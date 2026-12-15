<?php

use App\Models\AccessProfile;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $existing = AccessProfile::where('name', 'Default_viewer')->first();
            if ($existing) {
                return;
            }

            AccessProfile::where('is_default', true)->update(['is_default' => false]);

            AccessProfile::create([
                'name' => 'Default_viewer',
                'description' => 'Read-only access to transaction history, transaction details, and supplier payment history only. No exports, edits, or other modules until granted by an admin.',
                'base_role' => 'VIEWER',
                'permission_overrides' => AccessProfile::defaultViewerOverrides(),
                'landing_route' => 'transactions.index',
                'default_theme' => null,
                'default_sidebar_collapsed' => null,
                'is_default' => true,
            ]);
        });
    }

    public function down(): void
    {
        AccessProfile::where('name', 'Default_viewer')->delete();
    }
};
