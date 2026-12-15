<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('direct_brs_sessions', function (Blueprint $table) {
            $table->string('close_status', 32)->default('OPEN')->after('status');
            $table->foreignId('approved_by')->nullable()->after('close_status')->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->string('oracle_batch_ref', 120)->nullable()->after('approved_at');
            $table->timestamp('oracle_posted_at')->nullable()->after('oracle_batch_ref');

            $table->index('close_status');
        });
    }

    public function down(): void
    {
        Schema::table('direct_brs_sessions', function (Blueprint $table) {
            $table->dropIndex(['close_status']);
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn([
                'close_status',
                'approved_at',
                'oracle_batch_ref',
                'oracle_posted_at',
            ]);
        });
    }
};
