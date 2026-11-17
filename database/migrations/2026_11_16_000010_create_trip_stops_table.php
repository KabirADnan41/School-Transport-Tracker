<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trip_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trip_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stop_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('stop_order');
            $table->time('scheduled_time')->nullable();
            $table->dateTime('arrived_at')->nullable();
            $table->integer('delay_minutes')->nullable();

            $table->unique(['trip_id', 'stop_order']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trip_stops');
    }
};
