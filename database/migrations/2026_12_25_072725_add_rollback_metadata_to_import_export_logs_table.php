<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_export_logs', function (Blueprint $table) {
            $table->json('rollback_metadata')->nullable()->after('error_details');
            $table->timestamp('reverted_at')->nullable()->after('status');
            $table->foreignId('reverted_by')->nullable()->after('reverted_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('import_export_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reverted_by');
            $table->dropColumn(['rollback_metadata', 'reverted_at']);
        });
    }
};
