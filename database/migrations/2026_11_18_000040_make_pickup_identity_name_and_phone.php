<?php

use App\Models\AuthorizedPickup;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Follow-up to 2026_11_18_000030. That migration made the phone number alone the identity of a pickup
 * person (UNIQUE guardian + child + phone), which wrongly stops two different people who share one phone
 * (for example a household landline) from both being listed. Owner decision 2026-11-18: a person is
 * identified by the normalised NAME together with the normalised PHONE.
 *
 *   up():   add name_key, backfill it, add UNIQUE(guardian_id, student_id, phone_digits, name_key),
 *           then drop the old phone-only key. Every old row satisfied the stricter old key, so the
 *           new key cannot be violated by existing data. The new key is added BEFORE the old one is
 *           dropped so the guardian foreign key always has a supporting index.
 *   down(): refuses (changing nothing) if people sharing a phone now exist, because the old key could not
 *           hold them; otherwise restores the old key and drops name_key.
 *
 * Names are normalised by AuthorizedPickup::nameKey(), the same function the model uses on every save, so a
 * backfilled row and a freshly saved row always agree. Every step is guarded so a half-finished run can be
 * repeated (MySQL cannot roll DDL back).
 */
return new class extends Migration
{
    private const TABLE = 'authorized_pickups';
    private const OLD_KEY = 'authorized_pickups_person_unique';
    private const NEW_KEY = 'authorized_pickups_identity_unique';

    public function up(): void
    {
        if (! Schema::hasColumn(self::TABLE, 'name_key')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $column = $table->string('name_key', 255)->default('')->after('phone_digits');

                // Exact comparison of the normalised name. MySQL's default *_ci collations are case-, accent-
                // and some combining-mark-insensitive (e.g. the Bengali nukta), which would merge distinct names.
                // The normaliser already folds case, so a binary collation loses nothing. (SQLite compares exactly.)
                if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                    $column->collation('utf8mb4_bin');
                }
            });
        }

        DB::table(self::TABLE)->orderBy('id')->each(function ($row) {
            DB::table(self::TABLE)->where('id', $row->id)->update(['name_key' => AuthorizedPickup::nameKey($row->name)]);
        });

        if (! Schema::hasIndex(self::TABLE, self::NEW_KEY)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unique(['guardian_id', 'student_id', 'phone_digits', 'name_key'], self::NEW_KEY);
            });
        }

        if (Schema::hasIndex(self::TABLE, self::OLD_KEY)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropUnique(self::OLD_KEY);
            });
        }
    }

    public function down(): void
    {
        $shared = DB::table(self::TABLE)
            ->select('guardian_id', 'student_id', 'phone_digits')
            ->groupBy('guardian_id', 'student_id', 'phone_digits')
            ->havingRaw('count(*) > 1')
            ->get()
            ->count();

        if ($shared > 0) {
            throw new RuntimeException("{$shared} group(s) of pickup people share a phone number for the same guardian and child. The older phone-only unique key cannot hold them. Remove or change them manually, then roll back again. Nothing was changed.");
        }

        if (! Schema::hasIndex(self::TABLE, self::OLD_KEY)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unique(['guardian_id', 'student_id', 'phone_digits'], self::OLD_KEY);
            });
        }

        if (Schema::hasIndex(self::TABLE, self::NEW_KEY)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropUnique(self::NEW_KEY);
            });
        }

        if (Schema::hasColumn(self::TABLE, 'name_key')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropColumn('name_key');
            });
        }
    }
};
