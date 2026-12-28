<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Closed by the system because the stop was corrected to on time (it may reopen), not closed by a person. */
    public function up(): void
    {
        Schema::table('alerts', function (Blueprint $table) {
            $table->boolean('auto_resolved')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('alerts', function (Blueprint $table) {
            $table->dropColumn('auto_resolved');
        });
    }
};
