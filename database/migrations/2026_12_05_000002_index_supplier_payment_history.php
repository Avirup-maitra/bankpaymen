<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('bank_transactions',function(Blueprint $t) {
            $t->index(['beneficiary_name','liquidation_date'],'supplier_name_payment_date');
            $t->index(['beneficiary_name','transaction_date'],'supplier_name_tx_date');
            $t->index(['beneficiary_account_no','liquidation_date'],'supplier_account_payment_date');
            $t->index(['beneficiary_account_no','transaction_date'],'supplier_account_tx_date');
        });
    }
    public function down(): void
    {
        Schema::table('bank_transactions',function(Blueprint $t) {
            foreach(['supplier_name_payment_date','supplier_name_tx_date','supplier_account_payment_date','supplier_account_tx_date'] as $name) $t->dropIndex($name);
        });
    }
};
