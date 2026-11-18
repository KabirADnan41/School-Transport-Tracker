<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Makes "one nomination per person per child per guardian" a database guarantee instead of a
 * check-then-insert that two simultaneous submissions can both pass. The person is identified by
 * the digits of the phone number, so "017-1111-1111" and "01711111111" are the same person.
 *
 * The key includes guardian_id and student_id, so the same person may still be nominated for another
 * child, or by another guardian of the same child. Existing rows are backfilled. If the table already
 * holds duplicates the migration stops BEFORE changing the schema (MySQL cannot roll DDL back) and
 * deletes nothing; resolve them manually and re-run.
 */
return new class extends Migration
{
    public function up(): void
    {
        $digitsById = [];
        $seen = [];
        $duplicates = 0;

        foreach (DB::table('authorized_pickups')->orderBy('id')->get(['id', 'guardian_id', 'student_id', 'phone']) as $row) {
            $digits = preg_replace('/\D+/', '', $row->phone);
            $digitsById[$row->id] = $digits;

            $key = "{$row->guardian_id}|{$row->student_id}|{$digits}";
            if (isset($seen[$key])) {
                $duplicates++;
            }
            $seen[$key] = true;
        }

        if ($duplicates > 0) {
            throw new RuntimeException("{$duplicates} duplicate pickup nomination(s) exist (same guardian, child and phone number). Resolve them manually, then re-run this migration. Nothing was changed.");
        }

        if (! Schema::hasColumn('authorized_pickups', 'phone_digits')) {
            Schema::table('authorized_pickups', function (Blueprint $table) {
                $table->string('phone_digits', 20)->default('')->after('phone');
            });
        }

        foreach ($digitsById as $id => $digits) {
            DB::table('authorized_pickups')->where('id', $id)->update(['phone_digits' => $digits]);
        }

        Schema::table('authorized_pickups', function (Blueprint $table) {
            $table->unique(['guardian_id', 'student_id', 'phone_digits'], 'authorized_pickups_person_unique');
        });
    }

    public function down(): void
    {
        Schema::table('authorized_pickups', function (Blueprint $table) {
            $table->dropUnique('authorized_pickups_person_unique');
        });

        Schema::table('authorized_pickups', function (Blueprint $table) {
            $table->dropColumn('phone_digits');
        });
    }
};
