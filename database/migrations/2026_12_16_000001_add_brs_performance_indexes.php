<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('direct_brs_line_states')) {
            Schema::table('direct_brs_line_states', function (Blueprint $table) {
                $table->index(['direct_brs_session_id', 'brs_status'], 'idx_brs_line_sess_status');
                $table->index('bank_statement_line_id', 'idx_brs_line_stmt_line');
            });
        }

        if (Schema::hasTable('direct_brs_erp_states')) {
            Schema::table('direct_brs_erp_states', function (Blueprint $table) {
                $table->index(['direct_brs_session_id', 'brs_status', 'match_rule'], 'idx_brs_erp_sess_status_rule');
                $table->index(['direct_brs_session_id', 'match_group_id'], 'idx_brs_erp_sess_group');
                $table->index('erp_cash_book_entry_id', 'idx_brs_erp_entry');
            });
        }

        if (Schema::hasTable('direct_brs_sessions')) {
            Schema::table('direct_brs_sessions', function (Blueprint $table) {
                $table->index(['erp_cash_book_id', 'bank_statement_id'], 'idx_brs_sess_book_stmt');
            });
        }

        if (Schema::hasTable('bank_statement_lines')) {
            Schema::table('bank_statement_lines', function (Blueprint $table) {
                $table->index(['bank_statement_id', 'value_date'], 'idx_bsl_stmt_val_date');
                $table->index(['bank_statement_id', 'direction', 'amount'], 'idx_bsl_stmt_dir_amt');
                $table->index(['bank_statement_id', 'duplicate_of_id'], 'idx_bsl_stmt_dup');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('bank_statement_lines')) {
            Schema::table('bank_statement_lines', function (Blueprint $table) {
                $table->dropIndex('idx_bsl_stmt_val_date');
                $table->dropIndex('idx_bsl_stmt_dir_amt');
                $table->dropIndex('idx_bsl_stmt_dup');
            });
        }

        if (Schema::hasTable('direct_brs_sessions')) {
            Schema::table('direct_brs_sessions', function (Blueprint $table) {
                $table->dropIndex('idx_brs_sess_book_stmt');
            });
        }

        if (Schema::hasTable('direct_brs_erp_states')) {
            Schema::table('direct_brs_erp_states', function (Blueprint $table) {
                $table->dropIndex('idx_brs_erp_sess_status_rule');
                $table->dropIndex('idx_brs_erp_sess_group');
                $table->dropIndex('idx_brs_erp_entry');
            });
        }

        if (Schema::hasTable('direct_brs_line_states')) {
            Schema::table('direct_brs_line_states', function (Blueprint $table) {
                $table->dropIndex('idx_brs_line_sess_status');
                $table->dropIndex('idx_brs_line_stmt_line');
            });
        }
    }
};
