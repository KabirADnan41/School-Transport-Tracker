<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SRS F14: the day the wrong-PIN count belongs to, so it starts again each day.
        Schema::table('guardians', function (Blueprint $table) {
            $table->date('pin_attempts_on')->nullable()->after('failed_pin_attempts');
        });
    }

    public function down(): void
    {
        Schema::table('guardians', function (Blueprint $table) {
            $table->dropColumn('pin_attempts_on');
        });
    }
};
