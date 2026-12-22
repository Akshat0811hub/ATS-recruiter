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
        Schema::table('tasks', function (Blueprint $table) {
            if (! Schema::hasColumn('tasks', 'reminder_before_minutes')) {
                $table->unsignedSmallInteger('reminder_before_minutes')->default(15)->after('due_time');
            }
            if (! Schema::hasColumn('tasks', 'second_reminder_before_minutes')) {
                $table->unsignedSmallInteger('second_reminder_before_minutes')->nullable()->default(5)->after('reminder_before_minutes');
            }
            if (! Schema::hasColumn('tasks', 'first_reminder_sent_at')) {
                $table->timestamp('first_reminder_sent_at')->nullable()->after('second_reminder_before_minutes');
            }
            if (! Schema::hasColumn('tasks', 'second_reminder_sent_at')) {
                $table->timestamp('second_reminder_sent_at')->nullable()->after('first_reminder_sent_at');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            foreach (['second_reminder_sent_at', 'first_reminder_sent_at', 'second_reminder_before_minutes', 'reminder_before_minutes'] as $col) {
                if (Schema::hasColumn('tasks', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
