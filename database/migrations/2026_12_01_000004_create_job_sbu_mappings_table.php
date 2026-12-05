<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_sbu_mappings', function (Blueprint $t) {
            $t->id();
            $t->string('job_code', 60)->unique();
            $t->string('sbu_name', 190)->index();
            $t->string('location', 255)->nullable();
            $t->string('client_name', 255)->nullable();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_sbu_mappings');
    }
};
