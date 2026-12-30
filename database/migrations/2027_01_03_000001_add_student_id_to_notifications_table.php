<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The child a billing notification is about, so it can be removed once the fee is paid.
        Schema::table('notifications', function (Blueprint $table) {
            $table->foreignId('student_id')->nullable()->after('user_id')->constrained()->cascadeOnDelete();
            $table->index(['student_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex(['student_id', 'type']);
            $table->dropConstrainedForeignId('student_id');
        });
    }
};
