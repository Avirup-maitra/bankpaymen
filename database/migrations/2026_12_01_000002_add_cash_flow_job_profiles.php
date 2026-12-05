<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_cash_flow_profiles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('job_code', 60);
            $t->decimal('contract_value', 20, 2)->nullable();
            $t->decimal('budgeted_cost', 20, 2)->nullable();
            $t->date('planned_start_date')->nullable();
            $t->date('planned_end_date')->nullable();
            $t->date('forecast_end_date')->nullable();
            $t->date('actual_end_date')->nullable();
            $t->decimal('progress_percent', 5, 2)->nullable();
            $t->decimal('recoverable_claims', 20, 2)->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['user_id', 'job_code'], 'cash_flow_profile_owner_job');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_cash_flow_profiles');
    }
};
