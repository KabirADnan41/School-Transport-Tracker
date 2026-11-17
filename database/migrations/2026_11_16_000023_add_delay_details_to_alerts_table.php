<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alerts', function (Blueprint $table) {
            $table->foreignId('trip_stop_id')->nullable()->after('trip_id')->constrained()->cascadeOnDelete();
            $table->string('severity', 20)->default('minor')->after('type'); // minor | major | critical
            $table->unsignedInteger('delay_minutes')->nullable()->after('severity');
            $table->json('causes')->nullable()->after('message'); // possible causes, most likely first
        });
    }

    public function down(): void
    {
        Schema::table('alerts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('trip_stop_id');
            $table->dropColumn(['severity', 'delay_minutes', 'causes']);
        });
    }
};
