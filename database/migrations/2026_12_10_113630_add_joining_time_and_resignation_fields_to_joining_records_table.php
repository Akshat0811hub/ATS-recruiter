<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('joining_records', function (Blueprint $table) {
            $table->timestamp('actual_joining_at')->nullable()->after('actual_joining_date');
            $table->date('resigned_at')->nullable()->after('non_joining_reason')->index();
            $table->string('resignation_reason', 255)->nullable()->after('resigned_at');
            $table->text('resignation_feedback')->nullable()->after('resignation_reason');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('joining_records', function (Blueprint $table) {
            $table->dropIndex(['resigned_at']);
            $table->dropColumn([
                'actual_joining_at',
                'resigned_at',
                'resignation_reason',
                'resignation_feedback',
            ]);
        });
    }
};
