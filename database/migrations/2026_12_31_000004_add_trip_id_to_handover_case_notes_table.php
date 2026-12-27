<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // F3: a replacement attendant is noted against the trip, not against one child.
        Schema::table('handover_case_notes', function (Blueprint $table) {
            $table->unsignedBigInteger('boarding_event_id')->nullable()->change();
            $table->foreignId('trip_id')->nullable()->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        DB::table('handover_case_notes')->whereNull('boarding_event_id')->delete();

        Schema::table('handover_case_notes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('trip_id');
            $table->unsignedBigInteger('boarding_event_id')->nullable(false)->change();
        });
    }
};
