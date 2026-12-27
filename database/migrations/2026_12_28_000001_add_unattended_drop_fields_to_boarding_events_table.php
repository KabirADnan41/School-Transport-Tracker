<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boarding_events', function (Blueprint $table) {
            $table->dateTime('unattended_marked_at')->nullable()->after('dropped_off_at');
            $table->foreignId('unattended_marked_by')->nullable()->after('unattended_marked_at')->constrained('users')->nullOnDelete();
            $table->text('unattended_note')->nullable()->after('unattended_marked_by');
            $table->foreignId('handover_recorded_by')->nullable()->after('unattended_note')->constrained('users')->nullOnDelete();
            $table->text('handover_note')->nullable()->after('handover_recorded_by');
        });
    }

    public function down(): void
    {
        Schema::table('boarding_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('unattended_marked_by');
            $table->dropConstrainedForeignId('handover_recorded_by');
            $table->dropColumn(['unattended_marked_at', 'unattended_note', 'handover_note']);
        });
    }
};
