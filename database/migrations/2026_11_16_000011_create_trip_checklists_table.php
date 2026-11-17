<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trip_checklists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trip_id')->unique()->constrained()->cascadeOnDelete(); // 0..1 per trip
            $table->foreignId('driver_id')->constrained('users')->cascadeOnDelete();
            $table->boolean('tyres_ok')->default(false);
            $table->boolean('brakes_ok')->default(false);
            $table->boolean('lights_ok')->default(false);
            $table->boolean('first_aid_ok')->default(false);
            $table->boolean('doors_ok')->default(false);
            $table->boolean('passed')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trip_checklists');
    }
};
