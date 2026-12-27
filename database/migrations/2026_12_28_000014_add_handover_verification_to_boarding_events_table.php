<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boarding_events', function (Blueprint $table) {
            // SRS F14: how the child was released (pin | pickup | dispatcher) and whose PIN it was.
            $table->string('handover_method', 20)->nullable()->after('handover_note');
            $table->foreignId('verified_guardian_id')->nullable()->after('handover_method')->constrained('guardians')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('boarding_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('verified_guardian_id');
            $table->dropColumn('handover_method');
        });
    }
};
