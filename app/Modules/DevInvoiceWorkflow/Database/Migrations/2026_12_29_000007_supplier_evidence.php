<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dev_inv_hz_parties', function (Blueprint $t) {
            $t->unsignedBigInteger('party_id')->primary();
            $t->string('party_number', 30);
        });
        Schema::create('dev_inv_hr_locations_all', function (Blueprint $t) {
            $t->unsignedBigInteger('location_id')->primary();
            $t->string('location_code', 120);
        });
        Schema::create('dev_inv_jai_gst_states', function (Blueprint $t) {
            $t->unsignedBigInteger('party_reg_line_id')->primary();
            $t->char('state_code', 2);
        });
        // A count from the extract cannot identify an IBY_ACCOUNT_OWNERS row.
        Schema::create('dev_inv_iby_assignment_evidence', function (Blueprint $t) {
            $t->unsignedBigInteger('instrument_payment_use_id')->primary();
            $t->unsignedBigInteger('ext_bank_account_id');
            $t->unsignedBigInteger('party_id');
            $t->unsignedInteger('matching_owner_rows');
            $t->string('payment_function', 30);
            $t->dateTime('account_start')->nullable();
            $t->dateTime('account_end')->nullable();
        });
    }

    public function down(): void
    {
        throw new LogicException('Retain supplier evidence.');
    }
};
