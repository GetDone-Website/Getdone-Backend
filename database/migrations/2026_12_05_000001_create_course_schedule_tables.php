<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Jadwal perkuliahan: satu mata kuliah boleh punya banyak jadwal (mis. Teori + Praktikum).
        Schema::create('getdone_course_schedules', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained('getdone_users')->cascadeOnDelete();
            $t->foreignUuid('course_id')->constrained('getdone_courses')->cascadeOnDelete();
            $t->string('type', 20)->default('teori');   // teori | praktikum
            $t->string('day', 30);                       // Senin .. Sabtu
            $t->string('start_time', 5);                 // HH:MM
            $t->string('end_time', 5);                   // HH:MM
            $t->string('room', 150)->nullable();
            $t->string('lecturer', 200)->nullable();
            $t->timestampsTz();
            $t->index(['user_id', 'day']);
        });

        // Pemetaan jadwal <-> acara berulang di kalender "GetDone" (sinkron satu arah GetDone -> Google).
        Schema::create('getdone_google_course_event_links', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained('getdone_users')->cascadeOnDelete();
            $t->foreignUuid('schedule_id')->unique()->constrained('getdone_course_schedules')->cascadeOnDelete();
            $t->string('calendar_id');
            $t->string('google_event_id');
            $t->string('origin', 10)->default('push');
            $t->string('etag')->nullable();
            $t->timestampTz('google_updated_at')->nullable();
            $t->timestampTz('synced_at')->nullable();
            $t->timestampsTz();
            $t->unique(['user_id', 'calendar_id', 'google_event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('getdone_google_course_event_links');
        Schema::dropIfExists('getdone_course_schedules');
    }
};
