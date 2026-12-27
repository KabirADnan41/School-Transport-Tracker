<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** One row per online payment a guardian starts (bKash, Nagad or card). */
    public function up(): void
    {
        Schema::create('payment_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('request_token', 64)->nullable()->unique(); // one per pay form, so a double click is one payment
            $table->string('method', 20); // bkash | nagad | card
            $table->decimal('amount', 10, 2);
            $table->string('status', 20)->default('pending'); // pending | succeeded | failed | refund_due
            // Only a masked label is kept: "017••••5678" or "Visa •••• 4242". Card numbers and PINs are never stored.
            $table->string('account', 40);
            $table->text('wallet_number')->nullable(); // encrypted; cleared once the attempt ends
            $table->string('card_type', 10)->nullable(); // debit | credit
            $table->string('otp_hash')->nullable();
            $table->unsignedTinyInteger('tries')->default(0);
            $table->unsignedTinyInteger('resends')->default(0);
            $table->string('gateway_reference')->nullable();
            $table->string('refund_reference')->nullable();
            $table->string('failure_reason')->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();

            $table->index(['invoice_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_attempts');
    }
};
