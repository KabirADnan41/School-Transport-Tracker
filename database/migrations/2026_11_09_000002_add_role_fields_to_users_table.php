<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('provider_id')->nullable()->after('id')->constrained()->nullOnDelete();
            $table->string('phone', 20)->nullable()->unique()->after('email');
            $table->string('role', 20)->default('guardian')->after('password')->index();
            $table->boolean('is_active')->default(true)->after('role');

            // Drivers, attendants and guardians may sign in with a phone number only.
            $table->string('email')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('provider_id');
            $table->dropColumn(['phone', 'role', 'is_active']);
            $table->string('email')->nullable(false)->change();
        });
    }
};
