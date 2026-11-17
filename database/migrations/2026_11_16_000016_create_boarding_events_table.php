<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('boarding_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trip_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stop_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('attendant_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('boarding_status', 20)->default('pending'); // pending | boarded | absent
            $table->string('handover_status', 20)->default('pending'); // pending | verified | unattended
            $table->foreignId('authorized_pickup_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('boarded_at')->nullable();
            $table->dateTime('dropped_off_at')->nullable();

            $table->unique(['trip_id', 'student_id']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('boarding_events');
    }
};
