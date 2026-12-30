<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dev_inv_iby_account_owners', function (Blueprint $t) {
            $t->unsignedBigInteger('account_owner_id')->primary();
            $t->unsignedBigInteger('ext_bank_account_id');
            $t->unsignedBigInteger('account_owner_party_id')->index();
            $t->char('primary_flag', 1)->nullable();
            $t->dateTime('end_date')->nullable();
            $t->unique(['ext_bank_account_id', 'account_owner_party_id', 'primary_flag'], 'dev_inv_iby_owner_u2');
        });
        Schema::create('dev_inv_jai_gst_comparisons', function (Blueprint $t) {
            $t->unsignedBigInteger('vendor_id');
            $t->unsignedBigInteger('site_line');
            $t->unsignedBigInteger('unscoped_line');
            $t->string('gst_comparison', 12);
            $t->primary(['vendor_id', 'site_line', 'unscoped_line']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Retain supplier confirmations.');
    }
};
