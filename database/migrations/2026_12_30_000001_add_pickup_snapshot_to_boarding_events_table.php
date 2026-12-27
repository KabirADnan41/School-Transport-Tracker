<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Who received the child, kept on the boarding event so history survives deleting the pickup. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boarding_events', function (Blueprint $table) {
            $table->string('pickup_name')->nullable()->after('authorized_pickup_id');
            $table->string('pickup_relation')->nullable()->after('pickup_name');
        });

        // Fill past handovers while their pickup rows still exist.
        DB::table('authorized_pickups')
            ->whereIn('id', DB::table('boarding_events')->select('authorized_pickup_id'))
            ->orderBy('id')
            ->each(fn ($pickup) => DB::table('boarding_events')
                ->where('authorized_pickup_id', $pickup->id)
                ->update(['pickup_name' => $pickup->name, 'pickup_relation' => $pickup->relation]));
    }

    public function down(): void
    {
        Schema::table('boarding_events', function (Blueprint $table) {
            $table->dropColumn(['pickup_name', 'pickup_relation']);
        });
    }
};
