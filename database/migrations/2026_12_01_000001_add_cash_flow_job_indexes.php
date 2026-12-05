<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_cash_flow_reports', function (Blueprint $table) {
            $table->index(['job_code', 'period_to', 'period_from', 'id'], 'cash_flow_job_period');
            $table->index(['user_id', 'job_code', 'period_to', 'period_from', 'id'], 'cash_flow_owner_job_period');
        });
    }

    public function down(): void
    {
        Schema::table('job_cash_flow_reports', function (Blueprint $table) {
            $table->dropIndex('cash_flow_job_period');
            $table->dropIndex('cash_flow_owner_job_period');
        });
    }
};
