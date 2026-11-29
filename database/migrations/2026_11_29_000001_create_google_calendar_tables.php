<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Satu akun Google per pengguna GetDone; token disimpan terenkripsi (cast `encrypted` di model).
        Schema::create('getdone_google_accounts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->unique()->constrained('getdone_users')->cascadeOnDelete();
            $t->string('google_sub')->unique();          // satu akun Google hanya boleh tertaut ke satu pengguna
            $t->string('google_email')->nullable();
            $t->text('access_token');
            $t->text('refresh_token')->nullable();
            $t->timestampTz('token_expires_at')->nullable();
            $t->text('scopes')->nullable();
            $t->string('calendar_id')->nullable();        // kalender khusus "GetDone"
            $t->text('sync_token')->nullable();
            $t->timestampTz('last_synced_at')->nullable();
            $t->string('status', 20)->default('connected'); // connected | needs_reauth
            $t->string('last_error')->nullable();
            $t->timestampsTz();
        });

        // Pemetaan tugas <-> acara Google. origin: push (tugas->acara), google (acara di kalender GetDone->tugas), import (sekali impor dari kalender utama).
        Schema::create('getdone_google_event_links', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained('getdone_users')->cascadeOnDelete();
            $t->foreignUuid('task_id')->unique()->constrained('getdone_tasks')->cascadeOnDelete();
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
        Schema::dropIfExists('getdone_google_event_links');
        Schema::dropIfExists('getdone_google_accounts');
    }
};
