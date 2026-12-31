<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_logs', function (Blueprint $table): void {
            $table->uuid('share_request_id')->nullable();
            $table->unique(['related_id', 'triggered_by', 'share_request_id'], 'email_logs_share_request_unique');
        });
    }

    public function down(): void
    {
        Schema::table('email_logs', function (Blueprint $table): void {
            $table->dropUnique('email_logs_share_request_unique');
            $table->dropColumn('share_request_id');
        });
    }
};
