<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Reminders: the last reminder stage a guardian was sent for this invoice.
        Schema::table('invoices', function (Blueprint $table) {
            $table->smallInteger('reminded_stage')->nullable()->after('status');
        });

        // Why a student is suspended: unpaid fees ("dues", lifted by payment) or by hand ("manual", never lifted automatically).
        Schema::table('students', function (Blueprint $table) {
            $table->string('suspension_source', 20)->nullable()->after('status');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            // Lower-cased transaction ID while the payment counts; null for cash and voided payments. Unique, so two
            // requests at once cannot both record the same bKash transaction.
            $table->string('transaction_key', 120)->nullable()->unique();
        });

        $seen = [];
        DB::table('payments')->whereNotNull('transaction_id')->orderBy('id')->get()->each(function ($payment) use (&$seen) {
            $key = mb_strtolower(trim($payment->transaction_id));

            if ($key !== '' && ! isset($seen[$key])) {
                $seen[$key] = true;
                DB::table('payments')->where('id', $payment->id)->update(['transaction_key' => $key]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['transaction_key']);
            $table->dropConstrainedForeignId('voided_by');
            $table->dropColumn(['voided_at', 'void_reason', 'transaction_key']);
        });

        Schema::table('students', fn (Blueprint $table) => $table->dropColumn('suspension_source'));
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('reminded_stage'));
    }
};
