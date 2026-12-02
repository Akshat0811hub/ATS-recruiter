<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'reporting_manager_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedBigInteger('reporting_manager_id')->nullable()->after('team_id')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'reporting_manager_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropIndex(['reporting_manager_id']);
                $table->dropColumn('reporting_manager_id');
            });
        }
    }
};
