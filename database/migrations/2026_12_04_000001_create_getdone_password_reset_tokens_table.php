<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('getdone_password_reset_tokens')) {
            Schema::create('getdone_password_reset_tokens', function (Blueprint $t) {
                $t->string('email')->primary();
                $t->string('token');
                $t->timestampTz('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('getdone_password_reset_tokens');
    }
};
