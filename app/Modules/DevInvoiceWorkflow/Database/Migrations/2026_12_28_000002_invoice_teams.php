<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dev_inv_members', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id')->primary();
            $t->string('email')->unique();
            $t->unsignedBigInteger('unit_id')->index();
            $t->timestamp('assigned_at');
        });
        Schema::create('dev_inv_batches', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('unit_id');
            $t->string('name', 60);
            $t->unique(['unit_id', 'name']);
            $t->string('maker');
            $t->char('currency', 3);
            $t->unsignedInteger('control_count');
            $t->decimal('control_total', 20, 2);
            $t->date('batch_date');
            $t->timestamp('submitted_at')->nullable();
        });
        Schema::create('dev_inv_batch_items', function (Blueprint $t) {
            $t->string('ref', 40)->primary();
            $t->unsignedBigInteger('batch_id')->index();
        });
        Schema::create('dev_inv_suppliers', function (Blueprint $t) {
            $t->unsignedBigInteger('vendor_id')->primary();
            $t->string('vendor_num', 30)->unique();
            $t->string('vendor_name', 240);
            $t->char('pan', 10)->nullable()->unique();
            $t->boolean('active');
            $t->timestamps();
        });
        Schema::create('dev_inv_sites', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('vendor_site_id')->nullable()->unique();
            $t->unsignedBigInteger('vendor_id');
            $t->unsignedBigInteger('org_id')->index();
            $t->string('vendor_site_code', 15);
            $t->string('address', 240);
            $t->string('city', 60);
            $t->string('state', 60);
            $t->string('pin', 20);
            $t->char('gstin', 15)->nullable()->index();
            $t->boolean('pay_site');
            $t->boolean('active');
            $t->timestamps();
            $t->unique(['org_id', 'vendor_id', 'vendor_site_code'], 'dev_inv_site_key');
            $t->char('address_key', 64)->unique();
        });
        Schema::create('dev_inv_setup_log', function (Blueprint $t) {
            $t->id();
            $t->string('actor');
            $t->string('event', 40);
            $t->text('result');
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        throw new LogicException('Preserve module data. See ROLLOUT.md.');
    }
};
