<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_transactions', function (Blueprint $t) {
            $t->index(['debit_account_no', 'transaction_id'], 'brs_response_account_txid');
            $t->index(['debit_account_no', 'payment_ref_no'], 'brs_response_account_payref');
            $t->index(['debit_account_no', 'customer_ref_no'], 'brs_response_account_custref');
            $t->index(['debit_account_no', 'payment_identity'], 'brs_response_account_identity');
        });
    }

    public function down(): void
    {
        Schema::table('bank_transactions', function (Blueprint $t) {
            $t->dropIndex('brs_response_account_txid');
            $t->dropIndex('brs_response_account_payref');
            $t->dropIndex('brs_response_account_custref');
            $t->dropIndex('brs_response_account_identity');
        });
    }
};
