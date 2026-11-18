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
        $firstId = [];
        $duplicateIds = [];

        // cursor() streams rows; only id => digits is kept in memory.
        foreach (DB::table('authorized_pickups')->orderBy('id')->cursor() as $row) {
            $digits = preg_replace('/\D+/', '', $row->phone);
            $digitsById[$row->id] = $digits;

            $key = "{$row->guardian_id}|{$row->student_id}|{$digits}";
            if (isset($firstId[$key])) {
                $duplicateIds[] = "#{$row->id} (duplicates #{$firstId[$key]})";
            } else {
                $firstId[$key] = $row->id;
            }
        }

        if ($duplicateIds !== []) {
            $shown = implode(', ', array_slice($duplicateIds, 0, 20));
            throw new RuntimeException(count($duplicateIds).' duplicate pickup nomination(s) exist (same guardian, child and phone number): '.$shown.'. Resolve them manually, then re-run this migration. Nothing was changed.');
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
        // MySQL may have dropped guardian_id's foreign-key index once the unique key covered it. Add a plain
        // index first and keep it, so the foreign key always has a supporting index while the unique key goes
        // (a harmless extra index on engines that kept the original one). Unverified on MySQL 8.
        if (! Schema::hasIndex('authorized_pickups', ['guardian_id'])) {
            Schema::table('authorized_pickups', function (Blueprint $table) {
                $table->index('guardian_id');
            });
        }

        Schema::table('authorized_pickups', function (Blueprint $table) {
            $table->dropUnique('authorized_pickups_person_unique');
        });

        Schema::table('authorized_pickups', function (Blueprint $table) {
            $table->dropColumn('phone_digits');
        });
    }
};
