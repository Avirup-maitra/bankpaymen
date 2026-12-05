<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_cash_flow_lines', function (Blueprint $t) {
            $t->string('erp_line_id', 120)->nullable()->index();
            $t->char('entry_fingerprint', 64)->nullable()->index();
        });

        Schema::create('cash_flow_sync_states', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('job_code', 60)->index();
            $t->string('priority_tier', 20)->default('normal')->index();
            $t->string('priority_reason', 255)->nullable();
            $t->string('sync_mode', 30)->default('incremental');
            $t->string('sync_status', 30)->default('idle');
            $t->timestamp('last_synced_at')->nullable();
            $t->date('last_delta_date')->nullable();
            $t->string('last_watermark_cursor', 120)->nullable();
            $t->unsignedInteger('delta_lines_applied')->default(0);
            $t->text('last_error')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'job_code'], 'cf_sync_owner_job');
        });

        Schema::create('cash_flow_delta_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('source_type', 30)->index();
            $t->string('source_name', 255)->nullable();
            $t->char('file_hash', 64)->nullable()->index();
            $t->unsignedInteger('jobs_updated')->default(0);
            $t->unsignedInteger('rows_inserted')->default(0);
            $t->unsignedInteger('rows_skipped_duplicate')->default(0);
            $t->string('status', 30)->default('completed');
            $t->text('error_message')->nullable();
            $t->json('metadata')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_flow_delta_logs');
        Schema::dropIfExists('cash_flow_sync_states');
        Schema::table('job_cash_flow_lines', function (Blueprint $t) {
            $t->dropIndex(['erp_line_id']);
            $t->dropIndex(['entry_fingerprint']);
            $t->dropColumn(['erp_line_id', 'entry_fingerprint']);
        });
    }
};
