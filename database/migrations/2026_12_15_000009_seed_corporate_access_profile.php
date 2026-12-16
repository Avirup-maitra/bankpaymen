<?php

use App\Models\AccessProfile;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $attributes = [
            'description' => 'Basic Transactions & Supplier payment history view (all payment data) plus Reconciliation module access. Cannot add, import, or delete bank account mappings.',
            'base_role' => 'CORPORATE',
            'permission_overrides' => AccessProfile::corporateOverrides(),
            'landing_route' => 'reconciliation.index',
            'default_theme' => null,
            'default_sidebar_collapsed' => null,
            'is_default' => false,
        ];

        $existing = AccessProfile::where('name', 'Corporate')->first();
        if ($existing) {
            $existing->update($attributes);

            return;
        }

        AccessProfile::create(['name' => 'Corporate'] + $attributes);
    }

    public function down(): void
    {
        AccessProfile::where('name', 'Corporate')->delete();
    }
};
