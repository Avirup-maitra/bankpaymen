<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dev_inv_invoices', function (Blueprint $t) {
            $t->string('ref', 40)->primary();
            $t->string('maker');
            $t->string('status', 30)->index();
            $t->unsignedInteger('step');
            $t->boolean('sandbox');
            $t->string('mode', 20);
            $t->integer('version');
            $t->char('tip', 64);
            $t->longText('header');
            $t->string('invoice_num', 50);
            $t->bigInteger('vendor_id');
            $t->bigInteger('org_id');
            $t->integer('fy');
            $t->date('invoice_date');
            $t->string('sbu', 30);
            $t->decimal('amount', 18, 2);
            $t->unique(['vendor_id', 'org_id', 'fy', 'invoice_num'], 'dev_inv_duplicate');
        });
        foreach (['invoice_lines', 'attachments', 'approval_steps', 'staging_lines'] as $name) {
            Schema::create('dev_inv_'.$name, function (Blueprint $t) use ($name) {
                $t->id();
                $t->string('ref', 40)->index();
                $t->integer('position');
                $t->longText('data');
                $t->unique(['ref', 'position']);
                if ($name === 'invoice_lines') {
                    $t->decimal('amount', 18, 2);
                }
            });
        }
        Schema::create('dev_inv_approval_matrix', function (Blueprint $t) {
            $t->id();
            $t->string('sbu_code', 30);
            $t->string('invoice_type', 20);
            $t->string('po_match_type', 20);
            $t->decimal('min_amount', 18, 2);
            $t->decimal('max_amount', 18, 2);
            $t->text('roles');
            $t->index(['sbu_code', 'invoice_type', 'po_match_type'], 'dev_inv_matrix_lookup');
        });
        Schema::create('dev_inv_approval_chain', function (Blueprint $t) {
            $t->id('block_id');
            $t->string('chain_scope', 40);
            $t->string('invoice_ref_id', 40);
            $t->integer('block_index');
            $t->unique(['invoice_ref_id', 'block_index'], 'dev_inv_scope');
            $t->integer('step_no');
            foreach (['role_code', 'actor_email', 'actor_name', 'action', 'timestamp_utc', 'otp_mode', 'otp_verification_status'] as $key) {
                $t->string($key);
            }
            $t->text('comments');
            $t->string('otp_challenge_id')->nullable();
            $t->string('otp_verified_at')->nullable();
            $t->boolean('is_sandbox_simulation');
            foreach (['previous_hash', 'current_hash', 'payload_snapshot_hash'] as $key) {
                $t->char($key, 64);
            }
            $t->longText('snapshot');
            $t->longText('evidence');
            $t->longText('control');
        });
        Schema::create('dev_inv_otp_challenges', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->char('binding', 64)->index();
            $t->string('channel');
            $t->string('salted_hash');
            $t->integer('attempts')->default(0);
            $t->timestamp('expires_at');
            $t->timestamp('consumed_at')->nullable();
            $t->timestamps();
        });
        foreach (['operating_units', 'vendors', 'vendor_sites', 'gl_combinations'] as $name) {
            Schema::create('dev_inv_'.$name, function (Blueprint $t) {
                $t->unsignedBigInteger('id')->primary();
                $t->string('label');
                $t->bigInteger('org_id');
                $t->bigInteger('vendor_id')->nullable();
                $t->boolean('active')->default(true);
                $t->boolean('mock')->default(false);
            });
        }
        Schema::create('dev_inv_staging_headers', function (Blueprint $t) {
            $t->id('stg_batch_id');
            $t->string('web_invoice_ref_id', 40)->unique();
            $t->string('interface_status', 30);
            $t->char('chain_tip_hash', 64);
            $t->char('chain_verified_flag', 1);
            $t->longText('payload');
            foreach (['group_id', 'ebs_invoice_id', 'ebs_request_id'] as $key) {
                $t->string($key)->nullable();
            }
            $t->text('error_message')->nullable();
            $t->integer('retry_count')->default(0);
            $t->string('created_by');
            $t->dateTime('creation_date');
            $t->dateTime('last_updated_date');
        });
        Schema::create('dev_inv_sync_attempts', function (Blueprint $t) {
            $t->id();
            $t->string('ref', 40)->index();
            $t->string('operation');
            $t->text('result');
            $t->dateTime('created_at');
        });
        if (DB::getDriverName() === 'mysql') {
            foreach (['UPDATE', 'DELETE'] as $verb) {
                DB::unprepared("CREATE TRIGGER dev_inv_no_{$verb} BEFORE {$verb} ON dev_inv_approval_chain FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Append only'");
            }
        }
    }

    public function down(): void
    {
        throw new LogicException('Retain approval evidence. See module rollback guide.');
    }
};
