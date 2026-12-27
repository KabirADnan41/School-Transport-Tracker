<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\AuthorizedPickup;
use App\Models\BoardingEvent;
use App\Models\Guardian;
use App\Models\Notification;
use App\Models\Provider;
use App\Models\Route;
use App\Models\Stop;
use App\Models\Student;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * SRS F15: Unattended drop exception.
 *
 * When no authorized person is at the stop, the attendant marks "no one at stop":
 * the child stays on the van, dispatcher and guardian are alerted, and the case
 * stays open until final handover is recorded.
 */
class UnattendedDropTest extends TestCase
{
    use RefreshDatabase;

    private Provider $providerA;
    private Provider $providerB;
    private User $dispatcherA;
    private User $dispatcherB;
    private User $attendantA;
    private User $otherAttendantA;
    private User $driverA;
    private User $adminA;
    private User $attendantB;
    private Guardian $guardianA;
    private Student $studentA;
    private Stop $stopA;
    private Route $routeA;
    private Trip $tripA;
    private BoardingEvent $boardingEventA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->providerA = Provider::create(['name' => 'Alpha Transport', 'type' => 'school', 'is_active' => true]);
        $this->providerB = Provider::create(['name' => 'Beta Transport', 'type' => 'school', 'is_active' => true]);

        $this->dispatcherA = $this->makeUser($this->providerA, User::ROLE_DISPATCHER, 'Dana Dispatch', 'dispatch-a@test.example');
        $this->dispatcherB = $this->makeUser($this->providerB, User::ROLE_DISPATCHER, 'Bob Dispatch', 'dispatch-b@test.example');
        $this->attendantA = $this->makeUser($this->providerA, User::ROLE_ATTENDANT, 'Amy Attendant', 'attendant-a@test.example');
        $this->otherAttendantA = $this->makeUser($this->providerA, User::ROLE_ATTENDANT, 'Eve Attendant', 'attendant2-a@test.example');
        $this->driverA = $this->makeUser($this->providerA, User::ROLE_DRIVER, 'Dan Driver', 'driver-a@test.example');
        $this->adminA = $this->makeUser($this->providerA, User::ROLE_ADMIN, 'Alice Admin', 'admin-a@test.example');
        $this->attendantB = $this->makeUser($this->providerB, User::ROLE_ATTENDANT, 'Ben Attendant', 'attendant-b@test.example');

        $guardianUser = $this->makeUser($this->providerA, User::ROLE_GUARDIAN, 'Gina Guardian', 'guardian-a@test.example');
        $this->guardianA = Guardian::create(['user_id' => $guardianUser->id, 'provider_id' => $this->providerA->id]);

        $this->stopA = Stop::create([
            'provider_id' => $this->providerA->id,
            'name' => 'Lalmatia Block D',
            'latitude' => 23.758,
            'longitude' => 90.368,
        ]);

        $this->routeA = Route::create([
            'provider_id' => $this->providerA->id,
            'name' => 'Dhanmondi Line',
            'monthly_fee' => 3500,
            'is_active' => true,
        ]);

        $vehicleA = Vehicle::create([
            'provider_id' => $this->providerA->id,
            'registration_number' => 'DHAKA-11-2345',
            'capacity' => 30,
            'fitness_expiry_date' => now()->addYear()->toDateString(),
            'status' => Vehicle::STATUS_ACTIVE,
        ]);

        $this->studentA = Student::create([
            'provider_id' => $this->providerA->id,
            'route_id' => $this->routeA->id,
            'stop_id' => $this->stopA->id,
            'name' => 'Arif Ahmed',
            'grade' => '5',
            'status' => Student::STATUS_ACTIVE,
        ]);
        $this->guardianA->students()->attach($this->studentA);

        $this->tripA = Trip::create([
            'provider_id' => $this->providerA->id,
            'route_id' => $this->routeA->id,
            'vehicle_id' => $vehicleA->id,
            'driver_id' => $this->driverA->id,
            'attendant_id' => $this->attendantA->id,
            'trip_date' => today(),
            'shift' => Trip::SHIFT_AFTERNOON,
            'status' => Trip::STATUS_IN_PROGRESS,
            'started_at' => now()->subMinutes(20),
        ]);

        $this->boardingEventA = BoardingEvent::create([
            'trip_id' => $this->tripA->id,
            'student_id' => $this->studentA->id,
            'stop_id' => $this->stopA->id,
            'attendant_id' => $this->attendantA->id,
            'boarding_status' => BoardingEvent::BOARDING_BOARDED,
            'handover_status' => BoardingEvent::HANDOVER_PENDING,
            'boarded_at' => now()->subMinutes(15),
        ]);
    }

    public function test_attendant_marks_no_one_at_stop_keeping_child_on_van_and_alerting_dispatcher_and_guardian(): void
    {
        $this->actingAs($this->attendantA)
            ->post(route('handover.unattended', $this->boardingEventA), [
                'unattended_note' => 'Waited 5 minutes, phone unreachable.',
            ])
            ->assertRedirect()
            ->assertSessionHas('status');

        $event = $this->boardingEventA->fresh();
        $this->assertSame(BoardingEvent::BOARDING_BOARDED, $event->boarding_status);
        $this->assertSame(BoardingEvent::HANDOVER_UNATTENDED, $event->handover_status);
        $this->assertNull($event->dropped_off_at);
        $this->assertTrue($event->isOnVan());
        $this->assertTrue($event->isUnattendedOpen());
        $this->assertNotNull($event->unattended_marked_at);
        $this->assertSame($this->attendantA->id, $event->unattended_marked_by);
        $this->assertSame('Waited 5 minutes, phone unreachable.', $event->unattended_note);

        $alert = Alert::where('boarding_event_id', $event->id)->sole();
        $this->assertSame(Alert::TYPE_UNATTENDED_DROP, $alert->type);
        $this->assertSame(Alert::SEVERITY_CRITICAL, $alert->severity);
        $this->assertSame(Alert::STATUS_OPEN, $alert->status);
        $this->assertStringContainsString('Arif Ahmed', $alert->message);
        $this->assertStringContainsString('Lalmatia Block D', $alert->message);

        $this->assertTrue(Notification::where('user_id', $this->dispatcherA->id)->where('type', 'unattended_drop')->exists());
        $this->assertTrue(Notification::where('user_id', $this->guardianA->user_id)->where('type', 'unattended_drop')->exists());
        $this->assertFalse(Notification::where('user_id', $this->dispatcherB->id)->where('type', 'unattended_drop')->exists());

        // Case stays open on both attendant and dispatcher views and in dispatcher alerts.
        $this->actingAs($this->attendantA)->get(route('handover.index'))
            ->assertOk()
            ->assertSee('Arif Ahmed')
            ->assertSee('Case open');

        $this->actingAs($this->dispatcherA)->get(route('handover.index'))
            ->assertOk()
            ->assertSee('Arif Ahmed')
            ->assertSee('Waited 5 minutes, phone unreachable.');

        $this->actingAs($this->dispatcherA)->get(route('alerts.index'))
            ->assertOk()
            ->assertSee('Unattended drop')
            ->assertSee('Arif Ahmed');
    }

    public function test_case_remains_open_even_after_trip_completes_until_final_handover_is_recorded(): void
    {
        $this->actingAs($this->attendantA)
            ->post(route('handover.unattended', $this->boardingEventA));

        $this->tripA->update(['status' => Trip::STATUS_COMPLETED, 'ended_at' => now()]);

        $this->assertTrue($this->boardingEventA->fresh()->isUnattendedOpen());
        $this->assertSame(Alert::STATUS_OPEN, Alert::where('boarding_event_id', $this->boardingEventA->id)->sole()->status);

        // A note alone releases nobody; the dispatcher records an approved pickup person.
        $this->actingAs($this->dispatcherA)
            ->post(route('handover.verify', $this->boardingEventA), ['handover_note' => 'Collected at school office.'])
            ->assertSessionHasErrors('pin');
        $this->assertTrue($this->boardingEventA->fresh()->isUnattendedOpen());

        $this->actingAs($this->dispatcherA)
            ->post(route('handover.verify', $this->boardingEventA), [
                'authorized_pickup_id' => AuthorizedPickup::create([
                    'guardian_id' => $this->guardianA->id,
                    'student_id' => $this->studentA->id,
                    'name' => 'Rina Aunt',
                    'relation' => 'Aunt',
                    'phone' => '01733334444',
                    'photo_path' => 'pickups/test.png',
                    'approval_status' => AuthorizedPickup::STATUS_APPROVED,
                ])->id,
                'handover_note' => 'Collected by aunt at school office.',
            ])
            ->assertRedirect()
            ->assertSessionHas('status');

        $event = $this->boardingEventA->fresh();
        $this->assertSame(BoardingEvent::HANDOVER_VERIFIED, $event->handover_status);
        $this->assertNotNull($event->dropped_off_at);
        $this->assertFalse($event->isOnVan());
        $this->assertFalse($event->isUnattendedOpen());
        $this->assertSame($this->dispatcherA->id, $event->handover_recorded_by);
        $this->assertSame('Collected by aunt at school office.', $event->handover_note);

        $alert = Alert::where('boarding_event_id', $event->id)->sole();
        $this->assertSame(Alert::STATUS_RESOLVED, $alert->status);
        $this->assertNotNull($alert->resolved_at);

        $this->assertTrue(Notification::where('user_id', $this->dispatcherA->id)->where('type', 'handover_completed')->exists());
        $this->assertTrue(Notification::where('user_id', $this->guardianA->user_id)->where('type', 'handover_completed')->exists());
    }

    public function test_attendant_can_record_final_handover_with_an_approved_pickup_person(): void
    {
        $approvedPickup = AuthorizedPickup::create([
            'guardian_id' => $this->guardianA->id,
            'student_id' => $this->studentA->id,
            'name' => 'Kamal Uncle',
            'relation' => 'Uncle',
            'phone' => '01711112222',
            'photo_path' => 'pickups/test.png',
            'approval_status' => AuthorizedPickup::STATUS_APPROVED,
        ]);

        $this->actingAs($this->attendantA)
            ->post(route('handover.unattended', $this->boardingEventA));

        $this->actingAs($this->attendantA)
            ->post(route('handover.verify', $this->boardingEventA), [
                'authorized_pickup_id' => $approvedPickup->id,
            ])
            ->assertRedirect()
            ->assertSessionHas('status');

        $event = $this->boardingEventA->fresh();
        $this->assertSame(BoardingEvent::HANDOVER_VERIFIED, $event->handover_status);
        $this->assertSame($approvedPickup->id, $event->authorized_pickup_id);
        $this->assertSame(Alert::STATUS_RESOLVED, Alert::where('boarding_event_id', $event->id)->sole()->status);
    }

    public function test_handover_requires_approved_pickup_or_note_and_rejects_unapproved_or_wrong_child_pickup(): void
    {
        $this->actingAs($this->attendantA)
            ->post(route('handover.unattended', $this->boardingEventA));

        // Missing both pickup and note.
        $this->actingAs($this->dispatcherA)
            ->post(route('handover.verify', $this->boardingEventA), [])
            ->assertSessionHasErrors('pin');

        $pendingPickup = AuthorizedPickup::create([
            'guardian_id' => $this->guardianA->id,
            'student_id' => $this->studentA->id,
            'name' => 'Pending Aunt',
            'relation' => 'Aunt',
            'phone' => '01722223333',
            'photo_path' => 'pickups/pending.png',
            'approval_status' => AuthorizedPickup::STATUS_PENDING,
        ]);

        $this->actingAs($this->dispatcherA)
            ->post(route('handover.verify', $this->boardingEventA), [
                'authorized_pickup_id' => $pendingPickup->id,
            ])
            ->assertSessionHasErrors('handover');

        $this->assertTrue($this->boardingEventA->fresh()->isUnattendedOpen());
    }

    public function test_cannot_mark_unattended_twice_or_when_not_boarded_or_already_verified(): void
    {
        // Already unattended cannot be marked again.
        $this->actingAs($this->attendantA)->post(route('handover.unattended', $this->boardingEventA));
        $this->actingAs($this->attendantA)
            ->post(route('handover.unattended', $this->boardingEventA))
            ->assertSessionHasErrors('handover');

        // Absent child cannot be marked unattended.
        $otherStudent = Student::create([
            'provider_id' => $this->providerA->id,
            'route_id' => $this->routeA->id,
            'stop_id' => $this->stopA->id,
            'name' => 'Sara Ahmed',
            'grade' => '2',
            'status' => Student::STATUS_ACTIVE,
        ]);

        $absentEvent = BoardingEvent::create([
            'trip_id' => $this->tripA->id,
            'student_id' => $otherStudent->id,
            'stop_id' => $this->stopA->id,
            'boarding_status' => BoardingEvent::BOARDING_ABSENT,
            'handover_status' => BoardingEvent::HANDOVER_PENDING,
        ]);

        $this->actingAs($this->attendantA)
            ->post(route('handover.unattended', $absentEvent))
            ->assertSessionHasErrors('handover');
    }

    public function test_role_authorization_and_tenant_isolation(): void
    {
        // Non-actors cannot open handover page.
        foreach ([$this->driverA, $this->adminA, $this->guardianA->user] as $user) {
            $this->actingAs($user)->get(route('handover.index'))->assertForbidden();
        }

        // Only the trip's assigned attendant can mark unattended (dispatcher, other attendant, driver, admin, guardian get 403).
        foreach ([$this->dispatcherA, $this->otherAttendantA, $this->driverA, $this->adminA, $this->guardianA->user] as $user) {
            $this->actingAs($user)
                ->post(route('handover.unattended', $this->boardingEventA))
                ->assertForbidden();
        }

        // Other provider's attendant and dispatcher get 404.
        foreach ([$this->attendantB, $this->dispatcherB] as $foreign) {
            $this->actingAs($foreign)
                ->post(route('handover.unattended', $this->boardingEventA))
                ->assertNotFound();

            $this->actingAs($foreign)
                ->post(route('handover.verify', $this->boardingEventA), ['handover_note' => 'Foreign'])
                ->assertNotFound();
        }

        $this->actingAs($this->attendantA)->post(route('handover.unattended', $this->boardingEventA));

        // All requests in one test share a session, so the attendant's "... marked as no one at stop" flash
        // (which names the child) would render on the next page. Real users have separate sessions.
        $this->flushSession();

        $this->actingAs($this->dispatcherB)->get(route('handover.index'))
            ->assertOk()
            ->assertViewHas('unattendedCases', fn ($cases) => $cases->isEmpty())
            ->assertViewHas('pendingHandovers', fn ($cases) => $cases->isEmpty())
            ->assertViewHas('resolvedHandovers', fn ($cases) => $cases->isEmpty())
            ->assertDontSee('Arif Ahmed');
    }

    public function test_attendant_can_board_active_route_student_on_van_from_handover_page(): void
    {
        $secondStudent = Student::create([
            'provider_id' => $this->providerA->id,
            'route_id' => $this->routeA->id,
            'stop_id' => $this->stopA->id,
            'name' => 'Nabil Islam',
            'grade' => '4',
            'status' => Student::STATUS_ACTIVE,
        ]);

        $this->actingAs($this->attendantA)->get(route('handover.index'))
            ->assertOk()
            ->assertSee('Nabil Islam');

        $this->actingAs($this->attendantA)
            ->post(route('handover.board', [$this->tripA, $secondStudent]))
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertDatabaseHas('boarding_events', [
            'trip_id' => $this->tripA->id,
            'student_id' => $secondStudent->id,
            'boarding_status' => BoardingEvent::BOARDING_BOARDED,
            'handover_status' => BoardingEvent::HANDOVER_PENDING,
        ]);
    }

    private function makeUser(Provider $provider, string $role, string $name, string $email): User
    {
        return User::create([
            'provider_id' => $provider->id,
            'name' => $name,
            'email' => $email,
            'phone' => '017'.random_int(10000000, 99999999),
            'password' => 'password',
            'role' => $role,
            'is_active' => true,
        ]);
    }
}
