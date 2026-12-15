<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('description', 255)->nullable();
            $table->string('base_role', 20)->default('VIEWER');
            $table->json('permission_overrides')->nullable();
            $table->string('landing_route', 100)->nullable();
            $table->string('default_theme', 20)->nullable();
            $table->boolean('default_sidebar_collapsed')->nullable();
            $table->boolean('is_default')->default(false)->index();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('access_profile_id')->nullable()->after('role')->constrained('access_profiles')->nullOnDelete();
            $table->string('landing_route', 100)->nullable()->after('permission_overrides');
            $table->json('ui_preferences')->nullable()->after('landing_route');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('access_profile_id');
            $table->dropColumn(['landing_route', 'ui_preferences']);
        });

        Schema::dropIfExists('access_profiles');
    }
};
