<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('route_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('route_id')->constrained()->cascadeOnDelete();
            // A stop still used by a route cannot be deleted (Stop::canBeDeleted).
            $table->foreignId('stop_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('stop_order');
            $table->time('morning_scheduled_time')->nullable();
            $table->time('afternoon_scheduled_time')->nullable();

            $table->unique(['route_id', 'stop_id']);
            $table->unique(['route_id', 'stop_order']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('route_stops');
    }
};
