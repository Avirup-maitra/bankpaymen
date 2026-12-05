<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erp_cash_books', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('batch_id', 36);
            $t->string('erp_bank_name', 190);
            $t->string('bank_type', 20)->default('UNMAPPED');
            $t->string('account_number', 50)->default('');
            $t->string('original_filename');
            $t->char('file_hash', 64);
            $t->string('source_type', 20)->default('MANUAL');
            $t->date('date_from');
            $t->date('date_to');
            $t->string('payment_side', 10)->default('debit');
            $t->decimal('opening_balance', 20, 2)->nullable();
            $t->decimal('closing_balance', 20, 2)->nullable();
            $t->decimal('debit_total', 20, 2)->default(0);
            $t->decimal('credit_total', 20, 2)->default(0);
            $t->unsignedInteger('row_count')->default(0);
            $t->json('controls')->nullable();
            $t->string('status', 30)->default('imported')->index();
            $t->timestamp('matched_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'file_hash'], 'erp_cb_user_hash_unique');
            $t->index(['user_id', 'account_number'], 'erp_cb_user_account');
        });

        Schema::create('erp_cash_book_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('erp_cash_book_id')->constrained('erp_cash_books')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('source_row');
            $t->date('entry_date');
            $t->string('invoice_num', 120)->nullable();
            $t->string('vendor_name', 255)->nullable();
            $t->string('reference', 120)->nullable()->index();
            $t->char('erp_direction', 2); // DR or CR as printed in ERP Cash/Bank Book
            $t->char('bank_direction', 2); // DR or CR normalized to Bank Statement polarity
            $t->decimal('amount', 18, 2);
            $t->text('description')->nullable();
            $t->string('job_code', 60)->nullable();
            $t->json('references');
            $t->string('brs_status', 40)->default('ready')->index();
            $t->foreignId('matched_statement_line_id')->nullable()->constrained('bank_statement_lines')->nullOnDelete();
            $t->string('match_group_id', 64)->nullable();
            $t->string('match_rule', 60)->nullable();
            $t->string('discrepancy_type', 60)->nullable();
            $t->json('match_evidence')->nullable();
            $t->string('resolution_status', 30)->default('open');
            $t->text('review_note')->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->timestamps();
            $t->unique(['erp_cash_book_id', 'source_row'], 'erp_cb_entry_source_row');
            $t->index(['erp_cash_book_id', 'brs_status'], 'erp_cb_entry_status');
        });

        Schema::create('direct_brs_sessions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('erp_cash_book_id')->constrained('erp_cash_books')->cascadeOnDelete();
            $t->foreignId('bank_statement_id')->constrained('bank_statements')->cascadeOnDelete();
            $t->unsignedTinyInteger('date_tolerance')->default(3);
            $t->string('status', 40)->default('DISCREPANCIES_FOUND')->index();
            $t->decimal('bank_closing_balance', 20, 2)->nullable();
            $t->decimal('erp_closing_balance', 20, 2)->nullable();
            $t->unsignedInteger('matched_count')->default(0);
            $t->decimal('matched_amount', 20, 2)->default(0);
            $t->decimal('unpresented_erp_dr_amount', 20, 2)->default(0);
            $t->decimal('uncredited_erp_cr_amount', 20, 2)->default(0);
            $t->decimal('unbooked_bank_dr_amount', 20, 2)->default(0);
            $t->decimal('unbooked_bank_cr_amount', 20, 2)->default(0);
            $t->decimal('variance_amount', 20, 2)->default(0);
            $t->decimal('proof_difference', 20, 2)->nullable();
            $t->json('summary')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'created_at'], 'direct_brs_user_created');
        });

        Schema::create('direct_brs_line_states', function (Blueprint $t) {
            $t->id();
            $t->foreignId('direct_brs_session_id')->constrained('direct_brs_sessions')->cascadeOnDelete();
            $t->foreignId('bank_statement_line_id')->constrained('bank_statement_lines')->cascadeOnDelete();
            $t->string('brs_status', 40)->index();
            $t->foreignId('erp_cash_book_entry_id')->nullable()->constrained('erp_cash_book_entries')->nullOnDelete();
            $t->json('erp_entry_ids')->nullable();
            $t->decimal('variance_amount', 18, 2)->default(0);
            $t->string('match_rule', 60)->nullable();
            $t->text('discrepancy_note')->nullable();
            $t->string('resolution_status', 30)->default('open');
            $t->text('review_note')->nullable();
            $t->json('evidence')->nullable();
            $t->timestamps();
            $t->unique(['direct_brs_session_id', 'bank_statement_line_id'], 'direct_brs_line_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('direct_brs_line_states');
        Schema::dropIfExists('direct_brs_sessions');
        Schema::dropIfExists('erp_cash_book_entries');
        Schema::dropIfExists('erp_cash_books');
    }
};
