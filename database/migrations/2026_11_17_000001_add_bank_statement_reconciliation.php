<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('supersedes_id')->nullable()->constrained('bank_statements')->nullOnDelete();
            $t->string('bank_type', 10);
            $t->string('account_number', 50);
            $t->string('original_filename');
            $t->string('stored_path');
            $t->char('file_hash', 64);
            $t->date('date_from');
            $t->date('date_to');
            $t->unsignedInteger('row_count');
            $t->decimal('debit_total', 20, 2);
            $t->decimal('credit_total', 20, 2);
            $t->json('controls');
            $t->string('status', 30)->default('imported');
            $t->unsignedTinyInteger('date_tolerance')->default(3);
            $t->timestamp('matched_at')->nullable();
            $t->text('failure_message')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'bank_type', 'file_hash'], 'statement_file_unique');
            $t->index(['user_id', 'bank_type', 'account_number'], 'statement_owner_account');
        });
        Schema::create('bank_statement_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('bank_statement_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('source_row');
            $t->string('statement_transaction_id', 100)->nullable();
            $t->date('value_date');
            $t->string('posted_at_text', 100)->nullable();
            $t->text('narration');
            $t->char('direction', 2);
            $t->decimal('amount', 18, 2);
            $t->decimal('balance', 20, 2)->nullable();
            $t->json('references');
            $t->char('identity_hash', 64)->index();
            $t->foreignId('duplicate_of_id')->nullable()->constrained('bank_statement_lines')->nullOnDelete();
            $t->string('status', 30)->default('ready')->index();
            $t->text('match_explanation')->nullable();
            $t->json('match_evidence')->nullable();
            $t->foreignId('bank_transaction_id')->nullable()->constrained()->nullOnDelete();
            $t->text('review_note')->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->timestamps();
            $t->unique(['bank_statement_id', 'source_row'], 'statement_source_row');
        });
        Schema::create('statement_payment_claims', function (Blueprint $t) {
            $t->id();
            $t->foreignId('bank_statement_line_id')->unique()->constrained()->cascadeOnDelete();
            $t->char('payment_key', 64)->unique();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('statement_payment_claims');
        Schema::dropIfExists('bank_statement_lines');
        Schema::dropIfExists('bank_statements');
    }
};
