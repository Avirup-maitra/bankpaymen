<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_transactions', function (Blueprint $t) {
            $t->timestamp('brs_references_indexed_at')->nullable();
            $t->index(['debit_account_no', 'brs_references_indexed_at', 'id'], 'brs_response_pending_index');
            $t->index(['debit_account_no', 'amount', 'id'], 'brs_response_account_amount');
        });
        Schema::create('bank_transaction_references', function (Blueprint $t) {
            $t->id();
            $t->foreignId('bank_transaction_id')->constrained()->cascadeOnDelete();
            $t->string('account_number', 50);
            $t->string('reference_key', 100);
            $t->unique(['bank_transaction_id', 'reference_key'], 'brs_response_ref_unique');
            $t->index(['account_number', 'reference_key', 'bank_transaction_id'], 'brs_response_ref_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_transaction_references');
        Schema::table('bank_transactions', function (Blueprint $t) {
            $t->dropIndex('brs_response_pending_index');
            $t->dropIndex('brs_response_account_amount');
            $t->dropColumn('brs_references_indexed_at');
        });
    }
};
