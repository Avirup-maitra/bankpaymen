<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->boolean('distinct_settlement')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('bank_transactions', fn (Blueprint $table) => $table->dropColumn('distinct_settlement'));
    }
};
