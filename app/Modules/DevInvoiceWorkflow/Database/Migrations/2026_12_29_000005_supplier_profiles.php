<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Workbook snapshots are sparse. Oracle audit fields are populated only from source.
        $dictionary = json_decode(file_get_contents(__DIR__.'/../ebs-supplier-columns.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($dictionary as $name => $spec) {
            Schema::create('dev_inv_'.strtolower($name), function (Blueprint $t) use ($spec) {
                $pk = strtolower($spec['key']);
                foreach ($spec['columns'] as $column => [$type,$size]) {
                    $key = strtolower($column);
                    if ($pk === $key) {
                        $t->unsignedBigInteger($key)->primary();

                        continue;
                    }
                    $field = match ($type) {
                        'NUMBER' => str_ends_with($key, '_id') ? $t->bigInteger($key) : $t->decimal($key, 38, 10),
                        'VARCHAR2' => $size > 60 ? $t->text($key) : $t->string($key, $size),
                        'DATE' => $t->dateTime($key)
                    };
                    $field->nullable();
                    if (in_array($key, ['vendor_id', 'party_id', 'party_reg_id', 'party_site_id', 'org_id'], true)) {
                        $field->index();
                    }
                }
            });
        }

        // Projections of the payment tables deliberately store only masked bank references.
        Schema::create('dev_inv_iby_ext_bank_accounts', function (Blueprint $t) {
            $t->unsignedBigInteger('ext_bank_account_id')->primary();
            $t->unsignedBigInteger('bank_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('bank_name', 120);
            $t->string('branch_name', 120)->nullable();
            $t->string('ifsc', 11)->nullable();
            $t->string('currency_code', 3);
            $t->string('masked_bank_account_num', 8);
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
        });
        Schema::create('dev_inv_iby_external_payees_all', function (Blueprint $t) {
            $t->unsignedBigInteger('ext_payee_id')->primary();
            $t->unsignedBigInteger('payee_party_id')->index();
            $t->unsignedBigInteger('supplier_site_id')->nullable();
            $t->unsignedBigInteger('org_id')->nullable();
            $t->string('payment_function', 30);
        });
        Schema::create('dev_inv_iby_pmt_instr_uses_all', function (Blueprint $t) {
            $t->unsignedBigInteger('instrument_payment_use_id')->primary();
            $t->unsignedBigInteger('ext_pmt_party_id')->index();
            $t->unsignedBigInteger('instrument_id')->index();
            $t->string('instrument_type', 30);
            $t->string('payment_flow', 30);
            $t->unsignedInteger('order_of_preference')->nullable();
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
        });
        Schema::create('dev_inv_supplier_gst', function (Blueprint $t) {
            $t->unsignedBigInteger('vendor_id');
            $t->string('gstin', 15);
            $t->primary(['vendor_id', 'gstin']);
            $t->index('gstin');
            $t->string('state_code', 2)->index();
            $t->string('source', 30);
        });
        Schema::create('dev_inv_supplier_msme', function (Blueprint $t) {
            $t->unsignedBigInteger('vendor_id')->primary();
            $t->string('classification', 15);
            $t->string('udyam_number', 30)->nullable();
            $t->date('effective_from')->nullable();
            $t->date('effective_to')->nullable();
            $t->string('source', 30);
        });
        Schema::create('dev_inv_supplier_exchange', function (Blueprint $t) {
            $t->uuid('message_id')->primary();
            $t->unsignedBigInteger('vendor_id')->nullable()->index();
            $t->string('entity', 40);
            $t->string('record_key', 100);
            $t->string('direction', 10);
            $t->string('status', 20);
            $t->string('base_hash', 64);
            $t->text('payload');
            $t->string('actor');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        throw new LogicException('Retain supplier exchange history.');
    }
};
