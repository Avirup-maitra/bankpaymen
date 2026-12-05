<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_transactions', function (Blueprint $t) {
            $t->string('job_code', 60)->nullable()->index();
        });

        Schema::table('expected_payments', function (Blueprint $t) {
            $t->string('job_code', 60)->nullable()->index();
        });

        Schema::table('job_cash_flow_lines', function (Blueprint $t) {
            $t->foreignId('bank_transaction_id')->nullable()->constrained('bank_transactions')->nullOnDelete();
            $t->foreignId('expected_payment_id')->nullable()->constrained('expected_payments')->nullOnDelete();
            $t->foreignId('bank_statement_line_id')->nullable()->constrained('bank_statement_lines')->nullOnDelete();
            $t->string('link_status', 30)->default('unlinked')->index();
            $t->string('link_rule', 60)->nullable();
            $t->timestamp('linked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('job_cash_flow_lines', function (Blueprint $t) {
            $t->dropConstrainedForeignId('bank_statement_line_id');
            $t->dropConstrainedForeignId('expected_payment_id');
            $t->dropConstrainedForeignId('bank_transaction_id');
            $t->dropColumn(['link_status', 'link_rule', 'linked_at']);
        });

        Schema::table('expected_payments', function (Blueprint $t) {
            $t->dropIndex(['job_code']);
            $t->dropColumn('job_code');
        });

        Schema::table('bank_transactions', function (Blueprint $t) {
            $t->dropIndex(['job_code']);
            $t->dropColumn('job_code');
        });
    }
};
