<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Local extensions until the custom SUPPLIER_DETAILS form's source is confirmed.
        Schema::create('dev_inv_supplier_form', function (Blueprint $t) {
            $t->unsignedBigInteger('vendor_id');
            $t->unsignedBigInteger('vendor_site_id');
            $t->primary(['vendor_id', 'vendor_site_id']);
            foreach (['trade_name', 'authorized_person', 'area_of_work', 'mobile', 'email', 'vendor_type', 'epf_no', 'esic_no', 'bnr_supplier_no', 'remarks', 'additional_info'] as $field) {
                $t->string($field, 240)->nullable();
            }
            $t->unsignedBigInteger('related_vendor_id')->nullable();
            $t->unsignedBigInteger('related_site_id')->nullable();
            $t->date('relationship_from')->nullable();
            $t->date('relationship_to')->nullable();
            $t->char('primary_flag', 1)->nullable();
        });
        Schema::create('dev_inv_supplier_classifications', function (Blueprint $t) {
            $t->unsignedBigInteger('vendor_id')->primary();
            foreach (['context', 'vendor_category', 'msme_sub_category', 'msme_category'] as $field) {
                $t->string($field, 120)->nullable();
            }
            $t->char('women_flag', 1)->nullable();
        });
        Schema::create('dev_inv_supplier_bank_details', function (Blueprint $t) {
            $t->unsignedBigInteger('ext_bank_account_id')->primary();
            $t->string('account_type', 30)->nullable();
            $t->string('micr', 9)->nullable();
        });
        Schema::create('dev_inv_supplier_decisions', function (Blueprint $t) {
            $t->id();
            $t->uuid('message_id')->index();
            $t->string('action', 24);
            $t->string('actor');
            $t->string('remarks', 500)->nullable();
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        throw new LogicException('Retain supplier decisions.');
    }
};
