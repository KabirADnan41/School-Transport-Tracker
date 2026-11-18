<?php

namespace Tests\Feature;

use App\Models\AuthorizedPickup;
use App\Models\Guardian;
use App\Models\Provider;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Upgrade and rollback behaviour of 2026_11_18_000040 (pickup identity = guardian + child + phone + name).
 *
 * These tests alter the schema, and MySQL cannot roll DDL back inside a transaction, so each test starts from a
 * freshly built schema (migrate:fresh) instead of RefreshDatabase's transaction. The DatabaseMigrations trait is
 * deliberately not used: at teardown it rolls back EVERY migration, which would run this migration's down() with
 * leftover rows and an older SQLite-incompatible down() unrelated to this feature.
 */
class PickupIdentityMigrationTest extends TestCase
{
    private const TABLE = 'authorized_pickups';
    private const OLD_KEY = 'authorized_pickups_person_unique';
    private const NEW_KEY = 'authorized_pickups_identity_unique';

    private Guardian $guardian;
    private Student $child;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate:fresh')->assertSuccessful();

        $provider = Provider::create(['name' => 'Alpha Transport', 'type' => 'school', 'is_active' => true]);
        $user = User::create(['provider_id' => $provider->id, 'name' => 'Gina', 'email' => 'g@test.example', 'password' => 'password', 'role' => User::ROLE_GUARDIAN, 'is_active' => true]);
        $this->guardian = Guardian::create(['user_id' => $user->id, 'provider_id' => $provider->id]);
        $this->child = Student::create(['provider_id' => $provider->id, 'name' => 'Child', 'grade' => '3', 'status' => Student::STATUS_ACTIVE]);
    }

    protected function tearDown(): void
    {
        // Other test classes use RefreshDatabase, which migrates once per process on a real server; make it
        // re-check the schema after this class has been rewriting it.
        RefreshDatabaseState::$migrated = false;

        parent::tearDown();
    }

    public function test_the_current_schema_has_the_new_key_and_not_the_old_one(): void
    {
        $this->assertTrue(Schema::hasColumn(self::TABLE, 'name_key'));
        $this->assertTrue(Schema::hasIndex(self::TABLE, self::NEW_KEY));
        $this->assertFalse(Schema::hasIndex(self::TABLE, self::OLD_KEY));
    }

    public function test_on_mysql_the_name_key_is_compared_exactly_not_by_a_case_and_accent_insensitive_collation(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Collations are a MySQL/MariaDB concern (SQLite compares exactly).');
        }

        $collation = DB::selectOne(
            'select collation_name c from information_schema.columns where table_schema = database() and table_name = ? and column_name = ?',
            [self::TABLE, 'name_key'],
        )->c;
        $this->assertSame('utf8mb4_bin', $collation);

        // The real column must hold the worst-case normalised name (120 characters x up to 3), not just a number in a test.
        $width = (int) DB::selectOne(
            'select character_maximum_length w from information_schema.columns where table_schema = database() and table_name = ? and column_name = ?',
            [self::TABLE, 'name_key'],
        )->w;
        $this->assertGreaterThanOrEqual(360, $width);
        $this->pickup(str_repeat("\u{FB2C}", 120), '01733333333'); // strict mode would reject a too-narrow column

        // Names that a *_ci collation would merge are still different people.
        foreach (['José', 'Jose', "রড", "রড\u{09BC}"] as $name) {
            $this->pickup($name, '01711111111');
        }
        $this->assertSame(5, AuthorizedPickup::count()); // the four names above plus the long one
    }

    public function test_upgrading_existing_rows_backfills_the_name_key_and_then_allows_shared_phones(): void
    {
        $this->migration()->down(); // back to the phone-only key, as deployed after the previous migration
        $this->assertFalse(Schema::hasColumn(self::TABLE, 'name_key'));

        $this->legacyRow('  Rahim   Uddin ', '017-1111-1111');
        $this->legacyRow('Aunt Rina', '01822222222');

        $this->migration()->up();

        $this->assertSame(['aunt rina', 'rahim uddin'], DB::table(self::TABLE)->orderBy('name_key')->pluck('name_key')->all());
        $this->assertTrue(Schema::hasIndex(self::TABLE, self::NEW_KEY));
        $this->assertFalse(Schema::hasIndex(self::TABLE, self::OLD_KEY));

        // The point of the change: a different person may now share an existing phone ...
        $this->pickup('Someone Else', '017 1111 1111');
        $this->assertSame(3, AuthorizedPickup::count());

        // ... while the same person, typed differently, is still refused by the database.
        $this->expectException(UniqueConstraintViolationException::class);
        $this->pickup('RAHIM UDDIN', '01711111111');
    }

    public function test_rolling_back_is_refused_without_changing_anything_when_people_share_a_phone(): void
    {
        $this->pickup('Uncle Salim', '01711111111');
        $this->pickup('Aunt Rina', '01711111111'); // allowed now, but the old key could not hold it

        try {
            $this->migration()->down();
            $this->fail('down() should have refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Nothing was changed', $e->getMessage());
        }

        $this->assertTrue(Schema::hasColumn(self::TABLE, 'name_key'));
        $this->assertTrue(Schema::hasIndex(self::TABLE, self::NEW_KEY));
        $this->assertFalse(Schema::hasIndex(self::TABLE, self::OLD_KEY));
        $this->assertSame(2, DB::table(self::TABLE)->count()); // no data touched
    }

    public function test_a_clean_rollback_restores_the_phone_only_key_and_it_can_be_reapplied(): void
    {
        $this->pickup('Uncle Salim', '01711111111');

        $this->migration()->down();
        $this->assertFalse(Schema::hasColumn(self::TABLE, 'name_key'));
        $this->assertTrue(Schema::hasIndex(self::TABLE, self::OLD_KEY));
        $this->assertFalse(Schema::hasIndex(self::TABLE, self::NEW_KEY));

        // Under the old key a second person on the same phone is refused.
        try {
            $this->legacyRow('Aunt Rina', '017-1111-1111');
            $this->fail('The phone-only key should refuse a second person on the same phone.');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }

        $this->migration()->up();
        $this->assertTrue(Schema::hasIndex(self::TABLE, self::NEW_KEY));
        $this->assertSame(['uncle salim'], DB::table(self::TABLE)->pluck('name_key')->all());
    }

    public function test_running_up_or_down_twice_is_harmless(): void
    {
        $this->migration()->up();
        $this->migration()->up();
        $this->assertTrue(Schema::hasIndex(self::TABLE, self::NEW_KEY));
        $this->assertFalse(Schema::hasIndex(self::TABLE, self::OLD_KEY));

        $this->migration()->down();
        $this->migration()->down();
        $this->assertTrue(Schema::hasIndex(self::TABLE, self::OLD_KEY));
        $this->assertFalse(Schema::hasColumn(self::TABLE, 'name_key'));

        $this->migration()->up(); // and the final state is the normal one again
        $this->assertTrue(Schema::hasIndex(self::TABLE, self::NEW_KEY));
    }

    public function test_the_guardian_foreign_key_still_cascades_after_the_key_swap(): void
    {
        $this->pickup('Uncle Salim', '01711111111');
        $this->assertSame(1, DB::table(self::TABLE)->count());

        $this->guardian->delete();

        $this->assertSame(0, DB::table(self::TABLE)->count());
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_11_18_000040_make_pickup_identity_name_and_phone.php');
    }

    /** Written through the model, so the derived key columns are set exactly as in production. */
    private function pickup(string $name, string $phone): AuthorizedPickup
    {
        return AuthorizedPickup::create([
            'guardian_id' => $this->guardian->id, 'student_id' => $this->child->id,
            'name' => $name, 'relation' => 'Uncle', 'phone' => $phone,
            'approval_status' => AuthorizedPickup::STATUS_PENDING,
        ]);
    }

    /** A row as it exists in the phone-only schema (no name_key column yet). */
    private function legacyRow(string $name, string $phone): void
    {
        DB::table(self::TABLE)->insert([
            'guardian_id' => $this->guardian->id, 'student_id' => $this->child->id,
            'name' => $name, 'relation' => 'Uncle', 'phone' => $phone,
            'phone_digits' => preg_replace('/\D+/', '', $phone),
            'approval_status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
