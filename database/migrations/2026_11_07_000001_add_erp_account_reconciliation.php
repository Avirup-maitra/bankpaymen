<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_account_mappings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('erp_bank_name', 190);
            $t->string('bank_type', 10);
            $t->string('account_number', 50);
            $t->timestamps();
            $t->unique(['user_id', 'erp_bank_name']);
        });
        Schema::table('expected_payments', function (Blueprint $t) {
            $t->string('erp_bank_name', 190)->nullable();
            $t->string('source_filename')->nullable();
            $t->unsignedInteger('source_row')->nullable();
            $t->string('match_rule', 60)->nullable();
            $t->text('match_explanation')->nullable();
            $t->index(['user_id', 'bank_transaction_id'], 'expected_owner_match');
        });
        Schema::table('bank_transactions', function (Blueprint $t) {
            $t->index(['debit_account_no', 'transaction_date', 'amount'], 'reconcile_account_date_amount');
            $t->index('transaction_id', 'reconcile_transaction_reference');
            $t->index('payment_ref_no', 'reconcile_payment_reference');
        });
    }

    public function down(): void
    {
        Schema::table('bank_transactions', function (Blueprint $t) {
            $t->dropIndex('reconcile_account_date_amount');
            $t->dropIndex('reconcile_transaction_reference');
            $t->dropIndex('reconcile_payment_reference');
        });
        Schema::table('expected_payments', function (Blueprint $t) {
            $t->dropIndex('expected_owner_match');
            $t->dropColumn(['erp_bank_name', 'source_filename', 'source_row', 'match_rule', 'match_explanation']);
        });
        Schema::dropIfExists('bank_account_mappings');
    }
};
