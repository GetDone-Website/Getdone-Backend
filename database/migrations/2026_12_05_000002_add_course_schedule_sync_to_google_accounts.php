<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('getdone_google_accounts', function (Blueprint $table) {
            $table->boolean('sync_course_schedules')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('getdone_google_accounts', function (Blueprint $table) {
            $table->dropColumn('sync_course_schedules');
        });
    }
};
