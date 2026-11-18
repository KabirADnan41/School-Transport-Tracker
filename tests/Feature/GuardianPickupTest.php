<?php

namespace Tests\Feature;

use App\Models\AuthorizedPickup;
use App\Models\Guardian;
use App\Models\Provider;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * SRS F5: link guardians to students; guardians nominate pickup persons
 * (name, relation, phone, photo) that the provider admin approves.
 * All data is synthetic and built here; nothing depends on the demo seeder.
 */
class GuardianPickupTest extends TestCase
{
    use RefreshDatabase;

    /** A valid 1x1 PNG, so tests need no GD extension. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private Provider $providerA;
    private Provider $providerB;
    private User $adminA;
    private User $adminB;
    private User $dispatcherA;
    private Guardian $guardianA1;
    private Guardian $guardianA2;
    private Guardian $guardianB1;
    private Student $childA1;
    private Student $childA2;
    private Student $childB1;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->providerA = Provider::create(['name' => 'Alpha Transport', 'type' => 'school', 'is_active' => true]);
        $this->providerB = Provider::create(['name' => 'Beta Transport', 'type' => 'school', 'is_active' => true]);

        $this->adminA = $this->makeUser($this->providerA, User::ROLE_ADMIN, 'Alice Admin', 'admin-a@test.example');
        $this->adminB = $this->makeUser($this->providerB, User::ROLE_ADMIN, 'Bella Admin', 'admin-b@test.example');
        $this->dispatcherA = $this->makeUser($this->providerA, User::ROLE_DISPATCHER, 'Dana Dispatch', 'dispatch-a@test.example');

        $this->guardianA1 = $this->makeGuardian($this->providerA, 'Gina Alpha', 'g-a1@test.example');
        $this->guardianA2 = $this->makeGuardian($this->providerA, 'Hugo Alpha', 'g-a2@test.example');
        $this->guardianB1 = $this->makeGuardian($this->providerB, 'Iris Beta', 'g-b1@test.example');

        $this->childA1 = $this->makeStudent($this->providerA, 'Child One');
        $this->childA2 = $this->makeStudent($this->providerA, 'Child Two');
        $this->childB1 = $this->makeStudent($this->providerB, 'Child Three');

        $this->guardianA1->students()->attach($this->childA1);
        $this->guardianA2->students()->attach($this->childA2);
        $this->guardianB1->students()->attach($this->childB1);
    }

    // ---- guardian linking (admin) -------------------------------------------------

    public function test_admin_sees_only_their_own_providers_guardians(): void
    {
        $this->actingAs($this->adminA)->get(route('guardians.index'))
            ->assertOk()
            ->assertSee('Gina Alpha')
            ->assertSee('Hugo Alpha')
            ->assertDontSee('Iris Beta');
    }

    public function test_admin_links_students_to_a_guardian(): void
    {
        $this->actingAs($this->adminA)
            ->put(route('guardians.students.update', $this->guardianA1), ['student_ids' => [$this->childA1->id, $this->childA2->id]])
            ->assertRedirect(route('guardians.index'));

        $this->assertEqualsCanonicalizing(
            [$this->childA1->id, $this->childA2->id],
            $this->guardianA1->students()->pluck('students.id')->all(),
        );
    }

    public function test_a_child_can_have_more_than_one_guardian(): void
    {
        $this->actingAs($this->adminA)
            ->put(route('guardians.students.update', $this->guardianA2), ['student_ids' => [$this->childA1->id, $this->childA2->id]])
            ->assertRedirect(route('guardians.index'));

        $this->assertSame(2, $this->childA1->guardians()->count());
    }

    public function test_duplicate_ids_create_a_single_link(): void
    {
        $this->actingAs($this->adminA)
            ->put(route('guardians.students.update', $this->guardianA1), ['student_ids' => [$this->childA1->id, $this->childA1->id]])
            ->assertRedirect(route('guardians.index'));

        $this->assertSame(1, $this->guardianA1->students()->count());
        $this->assertSame(1, DB::table('guardian_student')->where('guardian_id', $this->guardianA1->id)->count());
    }

    public function test_a_student_from_another_provider_cannot_be_linked(): void
    {
        $this->actingAs($this->adminA)
            ->from(route('guardians.edit', $this->guardianA1))
            ->put(route('guardians.students.update', $this->guardianA1), ['student_ids' => [$this->childB1->id]])
            ->assertSessionHasErrors('student_ids.0');

        $this->assertSame([$this->childA1->id], $this->guardianA1->students()->pluck('students.id')->all());
    }

    public function test_non_numeric_student_ids_are_rejected(): void
    {
        $this->actingAs($this->adminA)
            ->put(route('guardians.students.update', $this->guardianA1), ['student_ids' => ['abc']])
            ->assertSessionHasErrors('student_ids.0');
    }

    public function test_an_admin_cannot_manage_another_providers_guardian(): void
    {
        $this->actingAs($this->adminB)->get(route('guardians.edit', $this->guardianA1))->assertNotFound();

        $this->actingAs($this->adminB)
            ->put(route('guardians.students.update', $this->guardianA1), ['student_ids' => [$this->childB1->id]])
            ->assertNotFound();

        $this->assertSame([$this->childA1->id], $this->guardianA1->students()->pluck('students.id')->all());
    }

    public function test_unlinking_a_child_removes_that_guardians_pickups_and_photos(): void
    {
        $pickup = $this->nominate($this->guardianA1, $this->childA1);
        Storage::disk('local')->assertExists($pickup->photo_path);

        $this->actingAs($this->adminA)
            ->put(route('guardians.students.update', $this->guardianA1), [])
            ->assertRedirect(route('guardians.index'));

        $this->assertSame(0, $this->guardianA1->students()->count());
        $this->assertDatabaseMissing('authorized_pickups', ['id' => $pickup->id]);
        Storage::disk('local')->assertMissing($pickup->photo_path);
    }

    public function test_only_admins_can_manage_guardian_links(): void
    {
        foreach ([$this->dispatcherA, $this->guardianA1->user] as $user) {
            $this->actingAs($user)->get(route('guardians.index'))->assertForbidden();
            $this->actingAs($user)->get(route('guardians.edit', $this->guardianA1))->assertForbidden();
            $this->actingAs($user)
                ->put(route('guardians.students.update', $this->guardianA1), ['student_ids' => [$this->childA2->id]])
                ->assertForbidden();
        }

        $this->assertSame([$this->childA1->id], $this->guardianA1->students()->pluck('students.id')->all());
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get(route('guardians.index'))->assertRedirect(route('login'));
        $this->get(route('pickups.index'))->assertRedirect(route('login'));
    }

    // ---- guardian nominates a pickup person ------------------------------------------

    public function test_a_guardian_adds_a_pickup_person_for_their_own_child(): void
    {
        $this->actingAs($this->guardianA1->user)
            ->post(route('pickups.store'), $this->payload($this->childA1))
            ->assertRedirect(route('pickups.index'));

        $pickup = AuthorizedPickup::sole();
        $this->assertSame($this->guardianA1->id, $pickup->guardian_id);
        $this->assertSame($this->childA1->id, $pickup->student_id);
        $this->assertSame('Uncle Salim', $pickup->name);
        $this->assertSame(AuthorizedPickup::STATUS_PENDING, $pickup->approval_status);
        Storage::disk('local')->assertExists($pickup->photo_path);
    }

    public function test_the_photo_is_kept_on_private_storage_not_the_public_disk(): void
    {
        $pickup = $this->nominate($this->guardianA1, $this->childA1);

        $this->assertStringStartsWith("pickups/{$this->providerA->id}/", $pickup->photo_path);
        Storage::disk('public')->assertMissing($pickup->photo_path);

        $html = $this->actingAs($this->guardianA1->user)->get(route('pickups.index'))->assertOk()->getContent();
        $this->assertStringContainsString(route('pickups.photo', $pickup), $html);
        $this->assertStringNotContainsString('/storage/', $html);
    }

    public function test_every_field_including_the_photo_is_required(): void
    {
        foreach (['student_id', 'name', 'relation', 'phone', 'photo'] as $field) {
            $payload = $this->payload($this->childA1);
            unset($payload[$field]);

            $this->actingAs($this->guardianA1->user)
                ->post(route('pickups.store'), $payload)
                ->assertSessionHasErrors($field);
        }

        $this->assertSame(0, AuthorizedPickup::count());
    }

    public function test_an_invalid_phone_is_rejected(): void
    {
        foreach (['call me', '++++++', '((((((', '12345'] as $phone) {
            $this->actingAs($this->guardianA1->user)
                ->post(route('pickups.store'), $this->payload($this->childA1, ['phone' => $phone]))
                ->assertSessionHasErrors('phone');
        }

        $this->assertSame(0, AuthorizedPickup::count());
    }

    public function test_a_guardian_account_without_a_profile_cannot_nominate_and_sees_an_empty_list(): void
    {
        $orphan = $this->makeUser($this->providerA, User::ROLE_GUARDIAN, 'Orphan Guardian', 'orphan@test.example');

        $this->actingAs($orphan)->get(route('pickups.create'))->assertForbidden();
        $this->actingAs($orphan)->post(route('pickups.store'), $this->payload($this->childA1))->assertForbidden();
        $this->actingAs($orphan)->get(route('pickups.index'))->assertOk()->assertSee('You have not added anyone yet.');
    }

    public function test_non_image_and_svg_uploads_are_rejected(): void
    {
        // Fake uploads report their type from the file name, so these exercise the type rules
        // (content sniffing of real uploads is done by Laravel and is not simulated here).
        $text = UploadedFile::fake()->createWithContent('notes.txt', 'this is not an image');
        $svg = UploadedFile::fake()->createWithContent('photo.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');

        foreach ([$text, $svg] as $file) {
            $this->actingAs($this->guardianA1->user)
                ->post(route('pickups.store'), $this->payload($this->childA1, ['photo' => $file]))
                ->assertSessionHasErrors('photo');
        }

        $this->assertSame(0, AuthorizedPickup::count());
    }

    public function test_an_oversized_photo_is_rejected(): void
    {
        $big = UploadedFile::fake()->createWithContent('photo.png', base64_decode(self::PNG).str_repeat('0', 2049 * 1024));

        $this->actingAs($this->guardianA1->user)
            ->post(route('pickups.store'), $this->payload($this->childA1, ['photo' => $big]))
            ->assertSessionHasErrors('photo');

        $this->assertSame(0, AuthorizedPickup::count());
    }

    public function test_a_guardian_cannot_nominate_for_a_child_that_is_not_theirs(): void
    {
        foreach ([$this->childA2, $this->childB1] as $other) {
            $this->actingAs($this->guardianA1->user)
                ->post(route('pickups.store'), $this->payload($other))
                ->assertSessionHasErrors('student_id');
        }

        $this->assertSame(0, AuthorizedPickup::count());
    }

    public function test_the_same_phone_cannot_be_listed_twice_for_one_child_however_it_is_formatted(): void
    {
        $this->nominate($this->guardianA1, $this->childA1);

        foreach (['01711111111', '017-1111-1111', '0171 111 1111'] as $phone) {
            $this->actingAs($this->guardianA1->user)
                ->post(route('pickups.store'), $this->payload($this->childA1, ['name' => 'Someone Else', 'phone' => $phone]))
                ->assertSessionHasErrors('phone');
        }

        $this->assertSame(1, AuthorizedPickup::count());
        $this->assertCount(1, Storage::disk('local')->allFiles('pickups')); // refused duplicates store no photo
    }

    // ---- duplicate-submission race (database-level guarantee) ----------------------------------------

    public function test_the_database_refuses_the_same_person_twice_for_one_guardian_and_child(): void
    {
        $this->pickupRow($this->guardianA1, $this->childA1, '01711111111');

        foreach (['017-1111-1111', '0171 111 1111', '(017) 11111111'] as $variant) {
            try {
                $this->pickupRow($this->guardianA1, $this->childA1, $variant);
                $this->fail("A duplicate written as {$variant} should have been refused.");
            } catch (UniqueConstraintViolationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(1, AuthorizedPickup::count());
    }

    public function test_the_digits_column_is_derived_from_the_phone_and_follows_updates(): void
    {
        $pickup = $this->pickupRow($this->guardianA1, $this->childA1, '017-1111-1111');
        $this->assertSame('01711111111', $pickup->phone_digits);

        $pickup->update(['phone' => '(017) 2222 2222']);
        $this->assertSame('01722222222', $pickup->fresh()->phone_digits);
    }

    public function test_a_lost_race_is_reported_as_a_phone_error_and_leaves_no_orphan_photo(): void
    {
        // The duplicate check passes, then a simultaneous submission of the same person lands first.
        $fired = false;
        AuthorizedPickup::creating(function () use (&$fired) {
            if (! $fired) {
                $fired = true;
                $this->pickupRow($this->guardianA1, $this->childA1, '017-1111-1111');
            }
        });

        try {
            $this->actingAs($this->guardianA1->user)
                ->post(route('pickups.store'), $this->payload($this->childA1))
                ->assertSessionHasErrors('phone');
        } finally {
            AuthorizedPickup::flushEventListeners();
        }

        $this->assertSame(1, AuthorizedPickup::count());
        $this->assertSame([], Storage::disk('local')->allFiles('pickups')); // the losing upload was cleaned up
    }

    public function test_the_constraint_does_not_block_legitimate_nominations(): void
    {
        $this->guardianA1->students()->attach($this->childA2); // a second child of the same guardian
        $this->guardianA2->students()->attach($this->childA1); // a second guardian of the first child

        $this->nominate($this->guardianA1, $this->childA1);                                      // the person, for child one
        $this->nominate($this->guardianA1, $this->childA2);                                      // the same person, for child two
        $this->nominate($this->guardianA2, $this->childA1);                                      // the same person, nominated by another guardian
        $this->nominate($this->guardianA1, $this->childA1, ['name' => 'Aunt Rina', 'phone' => '01822222222']); // a different person

        $this->assertSame(4, AuthorizedPickup::count());
    }

    public function test_a_removed_nomination_can_be_made_again(): void
    {
        $first = $this->nominate($this->guardianA1, $this->childA1);

        $this->actingAs($this->guardianA1->user)->delete(route('pickups.destroy', $first))->assertRedirect();
        $this->nominate($this->guardianA1, $this->childA1);

        $this->assertSame(1, AuthorizedPickup::count());
    }

    public function test_only_guardians_can_add_pickup_people(): void
    {
        foreach ([$this->adminA, $this->dispatcherA] as $user) {
            $this->actingAs($user)->get(route('pickups.create'))->assertForbidden();
            $this->actingAs($user)->post(route('pickups.store'), $this->payload($this->childA1))->assertForbidden();
        }

        $this->assertSame(0, AuthorizedPickup::count());
    }

    // ---- approval workflow (admin) ------------------------------------------------------

    public function test_the_admin_approves_and_rejects_nominations(): void
    {
        $pickup = $this->nominate($this->guardianA1, $this->childA1);

        $this->actingAs($this->adminA)->post(route('pickups.approve', $pickup))->assertRedirect();
        $this->assertSame(AuthorizedPickup::STATUS_APPROVED, $pickup->fresh()->approval_status);
        $this->assertTrue($pickup->fresh()->isApproved());

        // An approval can be revoked, and a rejection reconsidered.
        $this->actingAs($this->adminA)->post(route('pickups.reject', $pickup))->assertRedirect();
        $this->assertSame(AuthorizedPickup::STATUS_REJECTED, $pickup->fresh()->approval_status);

        $this->actingAs($this->adminA)->post(route('pickups.approve', $pickup))->assertRedirect();
        $this->assertSame(AuthorizedPickup::STATUS_APPROVED, $pickup->fresh()->approval_status);
    }

    public function test_repeating_the_same_decision_is_refused(): void
    {
        $pickup = $this->nominate($this->guardianA1, $this->childA1);
        $this->actingAs($this->adminA)->post(route('pickups.approve', $pickup));

        $this->actingAs($this->adminA)->post(route('pickups.approve', $pickup))->assertSessionHasErrors('pickup');
        $this->assertSame(AuthorizedPickup::STATUS_APPROVED, $pickup->fresh()->approval_status);
    }

    public function test_only_the_admin_decides_not_guardians_or_dispatchers(): void
    {
        $pickup = $this->nominate($this->guardianA1, $this->childA1);

        foreach ([$this->guardianA1->user, $this->guardianA2->user, $this->dispatcherA] as $user) {
            $this->actingAs($user)->post(route('pickups.approve', $pickup))->assertForbidden();
            $this->actingAs($user)->post(route('pickups.reject', $pickup))->assertForbidden();
        }

        $this->assertSame(AuthorizedPickup::STATUS_PENDING, $pickup->fresh()->approval_status);
    }

    public function test_an_admin_cannot_decide_another_providers_nomination(): void
    {
        $pickup = $this->nominate($this->guardianA1, $this->childA1);

        $this->actingAs($this->adminB)->post(route('pickups.approve', $pickup))->assertNotFound();
        $this->actingAs($this->adminB)->post(route('pickups.reject', $pickup))->assertNotFound();

        $this->assertSame(AuthorizedPickup::STATUS_PENDING, $pickup->fresh()->approval_status);
    }

    // ---- listing and tenant isolation ------------------------------------------------------

    public function test_guardians_see_only_their_own_nominations(): void
    {
        $this->nominate($this->guardianA1, $this->childA1, ['name' => 'Alpha Relative']);
        $this->nominate($this->guardianA2, $this->childA2, ['name' => 'Second Relative', 'phone' => '01822222222']);

        $this->actingAs($this->guardianA1->user)->get(route('pickups.index'))
            ->assertOk()
            ->assertSee('Alpha Relative')
            ->assertDontSee('Second Relative');
    }

    public function test_the_admin_sees_only_their_providers_nominations_and_can_filter(): void
    {
        $approved = $this->nominate($this->guardianA1, $this->childA1, ['name' => 'Approved Person']);
        $this->nominate($this->guardianA2, $this->childA2, ['name' => 'Waiting Person', 'phone' => '01822222222']);
        $this->nominate($this->guardianB1, $this->childB1, ['name' => 'Other Provider Person', 'phone' => '01933333333']);
        $this->actingAs($this->adminA)->post(route('pickups.approve', $approved));

        $this->actingAs($this->adminA)->get(route('pickups.index'))
            ->assertOk()
            ->assertSee('Approved Person')
            ->assertSee('Waiting Person')
            ->assertDontSee('Other Provider Person');

        $this->actingAs($this->adminA)->get(route('pickups.index', ['status' => 'pending']))
            ->assertSee('Waiting Person')
            ->assertDontSee('Approved Person');
    }

    public function test_dispatchers_cannot_open_the_pickup_list(): void
    {
        $this->actingAs($this->dispatcherA)->get(route('pickups.index'))->assertForbidden();
    }

    // ---- photo access ---------------------------------------------------------------------

    public function test_the_photo_is_served_only_to_the_owner_and_their_provider_admin(): void
    {
        $pickup = $this->nominate($this->guardianA1, $this->childA1);

        foreach ([$this->guardianA1->user, $this->adminA] as $allowed) {
            $response = $this->actingAs($allowed)->get(route('pickups.photo', $pickup))->assertOk();
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        }

        $this->actingAs($this->guardianA2->user)->get(route('pickups.photo', $pickup))->assertNotFound();
        $this->actingAs($this->guardianB1->user)->get(route('pickups.photo', $pickup))->assertNotFound();
        $this->actingAs($this->adminB)->get(route('pickups.photo', $pickup))->assertNotFound();
        $this->actingAs($this->dispatcherA)->get(route('pickups.photo', $pickup))->assertForbidden();
    }

    public function test_the_photo_requires_sign_in(): void
    {
        $pickup = $this->nominate($this->guardianA1, $this->childA1);
        $this->app['auth']->forgetGuards(); // nominate() acted as the guardian; this request is a guest

        $this->get(route('pickups.photo', $pickup))->assertRedirect(route('login'));
    }

    public function test_a_missing_photo_file_is_a_404(): void
    {
        $pickup = $this->nominate($this->guardianA1, $this->childA1);
        Storage::disk('local')->delete($pickup->photo_path);

        $this->actingAs($this->guardianA1->user)->get(route('pickups.photo', $pickup))->assertNotFound();
    }

    // ---- removing a nomination -----------------------------------------------------------------

    public function test_a_guardian_removes_their_own_nomination_and_its_photo(): void
    {
        $pickup = $this->nominate($this->guardianA1, $this->childA1);

        $this->actingAs($this->guardianA1->user)->delete(route('pickups.destroy', $pickup))->assertRedirect(route('pickups.index'));

        $this->assertDatabaseMissing('authorized_pickups', ['id' => $pickup->id]);
        Storage::disk('local')->assertMissing($pickup->photo_path);
    }

    public function test_nobody_else_can_remove_a_nomination(): void
    {
        $pickup = $this->nominate($this->guardianA1, $this->childA1);

        $this->actingAs($this->guardianA2->user)->delete(route('pickups.destroy', $pickup))->assertNotFound();
        $this->actingAs($this->adminA)->delete(route('pickups.destroy', $pickup))->assertForbidden();

        $this->assertDatabaseHas('authorized_pickups', ['id' => $pickup->id]);
        Storage::disk('local')->assertExists($pickup->photo_path);
    }

    // ---- navigation ------------------------------------------------------------------------------

    public function test_dashboard_links_for_admin_and_guardian_still_resolve(): void
    {
        $this->actingAs($this->adminA)->get(route('dashboard'))
            ->assertOk()->assertSee(route('guardians.index'), false)->assertSee(route('pickups.index'), false);

        $this->actingAs($this->guardianA1->user)->get(route('dashboard'))
            ->assertOk()->assertSee(route('pickups.index'), false);
    }

    // ---- helpers ------------------------------------------------------------------------------------

    private function makeUser(Provider $provider, string $role, string $name, string $email): User
    {
        return User::create([
            'provider_id' => $provider->id,
            'name' => $name,
            'email' => $email,
            'password' => 'password',
            'role' => $role,
            'is_active' => true,
        ]);
    }

    private function makeGuardian(Provider $provider, string $name, string $email): Guardian
    {
        $user = $this->makeUser($provider, User::ROLE_GUARDIAN, $name, $email);

        return Guardian::create(['user_id' => $user->id, 'provider_id' => $provider->id]);
    }

    private function makeStudent(Provider $provider, string $name): Student
    {
        return Student::create(['provider_id' => $provider->id, 'name' => $name, 'grade' => '3', 'status' => Student::STATUS_ACTIVE]);
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('face.png', base64_decode(self::PNG));
    }

    /** A nomination row written directly (no HTTP, no photo), to exercise the database constraint. */
    private function pickupRow(Guardian $guardian, Student $student, string $phone): AuthorizedPickup
    {
        return AuthorizedPickup::create([
            'guardian_id' => $guardian->id,
            'student_id' => $student->id,
            'name' => 'Row Person',
            'relation' => 'Uncle',
            'phone' => $phone,
            'approval_status' => AuthorizedPickup::STATUS_PENDING,
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(Student $student, array $overrides = []): array
    {
        return array_merge([
            'student_id' => $student->id,
            'name' => 'Uncle Salim',
            'relation' => 'Uncle',
            'phone' => '01711111111',
            'photo' => $this->photo(),
        ], $overrides);
    }

    /** Create a nomination through the real endpoint, so the photo is stored as in production. */
    private function nominate(Guardian $guardian, Student $student, array $overrides = []): AuthorizedPickup
    {
        $this->actingAs($guardian->user)
            ->post(route('pickups.store'), $this->payload($student, $overrides))
            ->assertRedirect(route('pickups.index'));

        // Drop the "was added" flash so it cannot leak into the next page a test renders.
        $this->flushSession();

        return AuthorizedPickup::query()
            ->where('guardian_id', $guardian->id)
            ->where('student_id', $student->id)
            ->latest('id')
            ->firstOrFail();
    }
}
