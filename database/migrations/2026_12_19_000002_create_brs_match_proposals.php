<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brs_match_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('direct_brs_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('maker_id')->constrained('users');
            $table->json('pair');
            $table->text('note');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('brs_match_proposals');
    }
};
