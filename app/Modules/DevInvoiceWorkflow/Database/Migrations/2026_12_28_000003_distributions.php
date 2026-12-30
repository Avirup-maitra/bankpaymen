<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dev_inv_distributions', function (Blueprint $t) {
            $t->id();
            $t->string('ref', 40);
            $t->unsignedInteger('line_no');
            $t->unsignedInteger('distribution_no');
            $t->unique(['ref', 'line_no', 'distribution_no'], 'dev_inv_distribution_key');
            $t->unsignedBigInteger('ccid');
            $t->date('gl_date');
            $t->decimal('amount', 18, 2);
            $t->text('details');
        });
        Schema::create('dev_inv_distribution_sets', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('unit_id');
            $t->string('name', 60);
            $t->string('kind', 10);
            $t->unique(['unit_id', 'name']);
            $t->text('accounts');
            $t->string('created_by');
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        throw new LogicException('Preserve distribution evidence.');
    }
};
