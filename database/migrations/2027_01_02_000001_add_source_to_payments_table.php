<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Whether a payment was typed in at the office or taken online is stored, not guessed from who recorded it. */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('source', 10)->default('office')->after('method'); // office | online
        });

        // Online payments are the ones whose transaction ID is the reference of a gateway payment attempt.
        DB::table('payments')
            ->whereNull('recorded_by')
            ->whereIn('transaction_id', DB::table('payment_attempts')->whereNotNull('gateway_reference')->select('gateway_reference'))
            ->update(['source' => 'online']);
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
