<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('bank_files', function(Blueprint $t) { $t->foreignId('supersedes_id')->nullable()->constrained('bank_files')->nullOnDelete(); $t->index(['status','received_at']); });
        Schema::table('bank_transactions', function(Blueprint $t) { $t->string('payment_identity',64)->nullable()->index(); $t->index(['bank_file_id','row_number']); $t->index(['liquidation_date','import_status']); });
        Schema::create('exception_cases',function(Blueprint $t) { $t->id(); $t->string('entity_type',30); $t->unsignedBigInteger('entity_id'); $t->string('status')->default('open'); $t->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete(); $t->text('note'); $t->foreignId('updated_by')->constrained('users'); $t->timestamps(); $t->unique(['entity_type','entity_id']); });
        Schema::create('saved_views',function(Blueprint $t) { $t->id(); $t->foreignId('user_id')->constrained()->cascadeOnDelete(); $t->string('name',100); $t->json('filters'); $t->timestamps(); $t->unique(['user_id','name']); });
        Schema::create('expected_payments',function(Blueprint $t) { $t->id(); $t->foreignId('user_id')->constrained()->cascadeOnDelete(); $t->string('batch_id',36); $t->string('reference',100); $t->string('bank_type',10); $t->decimal('amount',18,2); $t->string('debit_account_no',50); $t->string('beneficiary_account_no',50); $t->string('beneficiary_name')->nullable(); $t->date('expected_date'); $t->string('status')->default('unmatched')->index(); $t->foreignId('bank_transaction_id')->nullable()->constrained()->nullOnDelete(); $t->timestamp('checked_at')->nullable(); $t->text('review_note')->nullable(); $t->timestamps(); $t->unique(['user_id','bank_type','reference']); });
    }
    public function down(): void {
        Schema::dropIfExists('expected_payments'); Schema::dropIfExists('saved_views'); Schema::dropIfExists('exception_cases');
        Schema::table('bank_transactions',function(Blueprint $t){$t->dropIndex(['bank_file_id','row_number']);$t->dropIndex(['liquidation_date','import_status']);$t->dropColumn('payment_identity');});
        Schema::table('bank_files',function(Blueprint $t){$t->dropConstrainedForeignId('supersedes_id');$t->dropIndex(['status','received_at']);});
    }
};
