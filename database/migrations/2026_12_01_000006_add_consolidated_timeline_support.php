<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_cash_flow_reports', function (Blueprint $t) {
            $t->boolean('is_consolidated')->default(false)->index();
        });

        Schema::table('job_cash_flow_lines', function (Blueprint $t) {
            $t->boolean('is_incremental')->default(false)->index();
        });
    }

    public function down(): void
    {
        Schema::table('job_cash_flow_lines', function (Blueprint $t) {
            $t->dropIndex(['is_incremental']);
            $t->dropColumn('is_incremental');
        });

        Schema::table('job_cash_flow_reports', function (Blueprint $t) {
            $t->dropIndex(['is_consolidated']);
            $t->dropColumn('is_consolidated');
        });
    }
};
