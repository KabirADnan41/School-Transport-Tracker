<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('route_change_requests', function (Blueprint $table) {
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            // Why a due change could not be applied; also stops the daily run from repeating the same notice.
            $table->text('blocked_reason')->nullable(); // text: it embeds names of up to 255 characters
        });
    }

    public function down(): void
    {
        Schema::table('route_change_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('decided_by');
            $table->dropColumn(['decided_at', 'applied_at', 'blocked_reason']);
        });
    }
};
