<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_cash_flow_reports', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('original_filename');
            $t->string('stored_path');
            $t->char('file_hash', 64);
            $t->string('sheet_name');
            $t->string('job_code', 60);
            $t->string('job_name');
            $t->string('sbu');
            $t->date('period_from');
            $t->date('period_to');
            $t->date('activity_from');
            $t->date('activity_to');
            $t->decimal('opening_balance', 20, 2);
            $t->decimal('reported_closing', 20, 2);
            $t->string('status', 30);
            $t->unsignedInteger('line_count');
            $t->json('controls');
            $t->json('warnings');
            $t->unsignedSmallInteger('parser_version')->default(1);
            $t->timestamps();
            $t->unique(['user_id', 'file_hash'], 'cash_flow_owner_file');
            $t->index(['user_id', 'job_code', 'period_from'], 'cash_flow_owner_job');
        });
        Schema::create('job_cash_flow_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('report_id')->constrained('job_cash_flow_reports')->cascadeOnDelete();
            $t->string('kind', 15);
            $t->unsignedInteger('source_row');
            $t->unsignedInteger('invoice_source_row');
            $t->string('invoice_number');
            $t->date('invoice_date');
            $t->string('party_name');
            $t->decimal('invoice_amount', 20, 2)->nullable();
            $t->string('cheque_number')->nullable();
            $t->string('zone_bank_code', 60)->nullable();
            $t->date('flow_date');
            $t->decimal('amount', 20, 2);
            $t->unique(['report_id', 'source_row'], 'cash_flow_source_row');
            $t->index(['report_id', 'flow_date', 'kind'], 'cash_flow_date_kind');
        });
        Schema::create('job_cash_flow_months', function (Blueprint $t) {
            $t->id();
            $t->foreignId('report_id')->constrained('job_cash_flow_reports')->cascadeOnDelete();
            $t->unsignedInteger('source_row');
            $t->date('month');
            $t->decimal('collections', 20, 2);
            $t->decimal('transfers', 20, 2);
            $t->decimal('expenses', 20, 2);
            $t->unique(['report_id', 'month'], 'cash_flow_report_month');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_cash_flow_months');
        Schema::dropIfExists('job_cash_flow_lines');
        Schema::dropIfExists('job_cash_flow_reports');
    }
};
