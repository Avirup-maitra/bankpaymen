<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dev_inv_job_sources', function (Blueprint $table) {
            $table->unsignedBigInteger('unit_id')->primary();
            $table->unsignedBigInteger('org_id');
            $table->string('sbu_name', 190);
            $table->unique(['org_id', 'sbu_name']);
            $table->string('linked_by');
            $table->timestamp('linked_at');
        });
    }

    public function down(): void
    {
        throw new LogicException('Preserve invoice mapping evidence.');
    }
};
