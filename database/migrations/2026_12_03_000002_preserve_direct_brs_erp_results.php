<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('direct_brs_erp_states', function (Blueprint $t) {
            $t->id();
            $t->foreignId('direct_brs_session_id')->constrained('direct_brs_sessions')->cascadeOnDelete();
            $t->foreignId('erp_cash_book_entry_id')->constrained('erp_cash_book_entries')->cascadeOnDelete();
            $t->string('brs_status', 40);
            $t->foreignId('matched_statement_line_id')->nullable()->constrained('bank_statement_lines')->nullOnDelete();
            $t->string('match_group_id', 64)->nullable();
            $t->string('match_rule', 60)->nullable();
            $t->string('discrepancy_type', 60)->nullable();
            $t->json('match_evidence')->nullable();
            $t->string('resolution_status', 30)->default('open');
            $t->text('review_note')->nullable();
            $t->timestamps();
            $t->unique(['direct_brs_session_id', 'erp_cash_book_entry_id'], 'brs_erp_session_entry');
            $t->index(['direct_brs_session_id', 'brs_status'], 'brs_erp_session_status');
        });
        Schema::table('bank_transactions', function (Blueprint $t) {
            $t->index(['debit_account_no', 'invoice_id'], 'brs_response_account_invoice');
            $t->index(['debit_account_no', 'instrument_no'], 'brs_response_account_instrument');
        });
    }

    public function down(): void
    {
        Schema::table('bank_transactions', function (Blueprint $t) {
            $t->dropIndex('brs_response_account_invoice');
            $t->dropIndex('brs_response_account_instrument');
        });
        Schema::dropIfExists('direct_brs_erp_states');
    }
};
