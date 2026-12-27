<?php

namespace Tests\Feature;

use App\Models\BoardingEvent;
use App\Models\HandoverCaseNote;
use App\Models\Alert;
use App\Models\Guardian;
use App\Models\Notification;
use App\Models\Provider;
use App\Models\Route;
use App\Models\Stop;
use App\Models\Student;
use App\Models\Trip;
use App\Models\TripStop;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * SRS F11: Boarding attendance.
 *
 * At each stop the attendant marks each child as boarded, absent or no-show; the
 * guardian is notified; a child cannot be dropped off without first being marked boarded.
 */
class BoardingAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private Provider $provider;
    private User $dispatcher;
    private User $attendant;
    private User $guardianUser;
    private Guardian $guardian;
    private Route $route;
    private Stop $stop;
    private Stop $otherStop;
    private Trip $trip;
    private TripStop $tripStop;
    private TripStop $otherTripStop;
    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = Provider::create(['name' => 'Alpha Transport', 'type' => 'school', 'is_active' => true]);
        $this->dispatcher = $this->makeUser($this->provider, User::ROLE_DISPATCHER);
        $this->attendant = $this->makeUser($this->provider, User::ROLE_ATTENDANT);
        $this->guardianUser = $this->makeUser($this->provider, User::ROLE_GUARDIAN);
        $this->guardian = Guardian::create(['user_id' => $this->guardianUser->id, 'provider_id' => $this->provider->id]);

        $this->route = Route::create(['provider_id' => $this->provider->id, 'name' => 'Dhanmondi Line', 'monthly_fee' => 3500, 'is_active' => true]);
        $this->stop = Stop::create(['provider_id' => $this->provider->id, 'name' => 'Lalmatia Block D', 'latitude' => 23.758, 'longitude' => 90.368]);
        $this->otherStop = Stop::create(['provider_id' => $this->provider->id, 'name' => 'Science Lab', 'latitude' => 23.739, 'longitude' => 90.383]);

        $vehicle = Vehicle::create([
            'provider_id' => $this->provider->id,
            'registration_number' => 'DHAKA-11-2345',
            'capacity' => 30,
            'fitness_expiry_date' => now()->addYear()->toDateString(),
            'status' => Vehicle::STATUS_ACTIVE,
        ]);

        $this->trip = Trip::create([
            'provider_id' => $this->provider->id,
            'route_id' => $this->route->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $this->makeUser($this->provider, User::ROLE_DRIVER)->id,
            'attendant_id' => $this->attendant->id,
            'trip_date' => today(),
            'shift' => Trip::SHIFT_MORNING,
            'status' => Trip::STATUS_IN_PROGRESS,
            'started_at' => now()->subMinutes(20),
        ]);
        $this->tripStop = $this->trip->tripStops()->create(['stop_id' => $this->stop->id, 'stop_order' => 1]);
        $this->otherTripStop = $this->trip->tripStops()->create(['stop_id' => $this->otherStop->id, 'stop_order' => 2]);

        $this->student = $this->makeStudent('Arif Ahmed');
        $this->guardian->students()->attach($this->student);
    }

    public function test_attendant_sees_children_grouped_under_their_stop(): void
    {
        $this->makeStudent('Nabil Islam', ['stop_id' => $this->otherStop->id]);

        $this->actingAs($this->attendant)->get(route('boarding.index'))
            ->assertOk()
            ->assertSeeInOrder(['Lalmatia Block D', 'Arif Ahmed', 'Science Lab', 'Nabil Islam'])
            ->assertSee(route('boarding.mark', [$this->tripStop, $this->student]));
    }

    public function test_each_mark_is_recorded_and_the_guardian_notified_once(): void
    {
        foreach ([BoardingEvent::BOARDING_BOARDED, BoardingEvent::BOARDING_ABSENT, BoardingEvent::BOARDING_NO_SHOW] as $i => $status) {
            $student = $this->makeStudent("Child {$i}");
            $this->guardian->students()->attach($student);
            Notification::query()->delete();

            $this->mark($status, student: $student)->assertRedirect()->assertSessionHas('status');
            $this->mark($status, student: $student)->assertSessionHas('status');

            $event = BoardingEvent::where('student_id', $student->id)->sole();
            $this->assertSame($status, $event->boarding_status);
            $this->assertSame(BoardingEvent::HANDOVER_PENDING, $event->handover_status);
            $this->assertSame($this->stop->id, (int) $event->stop_id);
            $this->assertSame($this->attendant->id, (int) $event->attendant_id);
            $this->assertSame($status === BoardingEvent::BOARDING_BOARDED, $event->boarded_at !== null);

            $notification = Notification::sole();
            $this->assertSame($this->guardianUser->id, (int) $notification->user_id);
            $this->assertSame("boarding_{$status}", $notification->type);
            $this->assertStringContainsString("Child {$i}", $notification->body);
        }
    }

    public function test_a_correction_updates_the_record_and_tells_the_guardian_again(): void
    {
        $this->mark('absent');
        $this->mark('no_show');

        $this->assertSame(BoardingEvent::BOARDING_NO_SHOW, BoardingEvent::sole()->boarding_status);
        $this->assertSame(2, Notification::count());
        $this->assertStringContainsString('Correction', Notification::latest('id')->first()->body);

        $this->mark('boarded');
        $this->assertNotNull(BoardingEvent::sole()->boarded_at);
        $this->assertSame(3, Notification::count());
    }

    public function test_an_attendant_cannot_mark_a_boarded_child_as_not_on_the_van(): void
    {
        $this->mark('boarded');
        $boardedAt = BoardingEvent::sole()->boarded_at;

        foreach (['absent', 'no_show'] as $status) {
            $this->mark($status)->assertSessionHasErrors(['boarding' => 'Arif Ahmed is marked as boarded. Only dispatch can correct this: call them now.']);
        }

        $event = BoardingEvent::sole();
        $this->assertSame(BoardingEvent::BOARDING_BOARDED, $event->boarding_status);
        $this->assertEquals($boardedAt, $event->boarded_at);
        $this->assertSame(1, Notification::count());
        $this->actingAs($this->attendant)->get(route('boarding.index'))
            ->assertSee('call dispatch')
            ->assertDontSee(route('boarding.mark', [$this->tripStop, $this->student]));
    }

    public function test_dispatch_can_correct_a_boarded_child_keeping_the_history(): void
    {
        $this->mark('boarded');
        $boardedAt = BoardingEvent::sole()->boarded_at;
        $this->actingAs($this->dispatcher)->get(route('boarding.index'))
            ->assertSee(route('boarding.mark', [$this->tripStop, $this->student]));
        Notification::query()->delete();
        $this->travel(5)->minutes();

        $this->mark('absent', $this->dispatcher)->assertSessionHas('status');

        $event = BoardingEvent::sole();
        $this->assertSame(BoardingEvent::BOARDING_ABSENT, $event->boarding_status);
        $this->assertEquals($boardedAt, $event->boarded_at);
        $this->assertSame($this->attendant->id, (int) $event->attendant_id);
        $toDispatch = Notification::where('user_id', $this->dispatcher->id)->sole();
        $this->assertSame('boarding_corrected', $toDispatch->type);
        $this->assertStringContainsString($this->dispatcher->name, $toDispatch->body);
        $this->assertStringContainsString('Correction', Notification::where('user_id', $this->guardianUser->id)->sole()->body);
    }

    public function test_dispatch_cannot_take_a_child_off_the_van_while_locked_or_alerted(): void
    {
        $this->mark('boarded');
        $event = BoardingEvent::sole();
        $refused = function (string $why) {
            foreach (['absent', 'no_show'] as $status) {
                $this->mark($status, $this->dispatcher)->assertSessionHasErrors('boarding');
            }
            $this->assertSame(BoardingEvent::BOARDING_BOARDED, BoardingEvent::sole()->boarding_status, $why);
            $this->assertSame(0, HandoverCaseNote::count(), $why);
        };

        $guardian = Guardian::where('user_id', $this->guardianUser->id)->sole();
        $guardian->update(['pin_locked' => true]);
        $refused('guardian PIN locked');
        $guardian->update(['pin_locked' => false]);

        foreach ([Alert::TYPE_PIN_LOCK, Alert::TYPE_UNATTENDED_DROP] as $type) {
            $alert = Alert::create([
                'provider_id' => $this->provider->id, 'trip_id' => $event->trip_id, 'boarding_event_id' => $event->id,
                'type' => $type, 'severity' => Alert::SEVERITY_CRITICAL, 'status' => Alert::STATUS_ACKNOWLEDGED, 'message' => 'x',
            ]);
            $refused($type);
            $alert->resolve();
        }

        $this->mark('absent', $this->dispatcher)->assertSessionHas('status');
    }

    public function test_dispatch_must_give_a_reason_which_is_recorded(): void
    {
        $this->mark('boarded');
        $url = route('boarding.mark', [$this->tripStop, $this->student]);

        foreach ([null, '   ', str_repeat('x', 451)] as $reason) {
            $this->actingAs($this->dispatcher)->post($url, ['status' => 'absent', 'reason' => $reason])->assertSessionHasErrors('reason');
        }
        $this->assertSame(BoardingEvent::BOARDING_BOARDED, BoardingEvent::sole()->boarding_status);

        $this->actingAs($this->dispatcher)->followingRedirects()->from(route('boarding.index'))
            ->post($url, ['status' => 'absent', 'student' => $this->student->id])
            ->assertSee('aria-label="Reason for correcting Arif Ahmed"', false)
            ->assertSee('id="reason-error-'.$this->student->id.'"', false);

        $this->actingAs($this->dispatcher)->post($url, ['status' => 'absent', 'reason' => 'Parent collected him before departure'])
            ->assertSessionHas('status');

        $note = HandoverCaseNote::sole();
        $this->assertSame(
            [BoardingEvent::sole()->id, $this->dispatcher->id, 'Boarded to Absent: Parent collected him before departure'],
            [$note->boarding_event_id, $note->user_id, $note->note],
        );
        $this->assertNotNull($note->created_at);
    }

    public function test_dispatch_can_only_correct_a_boarded_child(): void
    {
        $this->mark('absent', $this->dispatcher)->assertSessionHasErrors('boarding');
        $this->assertSame(0, BoardingEvent::count());

        $this->mark('absent');
        $this->mark('no_show', $this->dispatcher)->assertSessionHasErrors('boarding');
        $this->mark('boarded', $this->dispatcher)->assertForbidden();
        $this->assertSame(BoardingEvent::BOARDING_ABSENT, BoardingEvent::sole()->boarding_status);
    }

    public function test_a_marked_child_moved_to_another_route_stays_on_this_trip(): void
    {
        $this->mark('boarded');
        $absent = $this->makeStudent('Nabil Islam');
        $this->mark('absent', student: $absent);

        $newRoute = Route::create(['provider_id' => $this->provider->id, 'name' => 'Uttara Line', 'monthly_fee' => 3000, 'is_active' => true]);
        $newStop = Stop::create(['provider_id' => $this->provider->id, 'name' => 'Uttara Sector 7', 'latitude' => 23.87, 'longitude' => 90.39]);
        Student::query()->update(['route_id' => $newRoute->id, 'stop_id' => $newStop->id]);

        $this->actingAs($this->attendant)->get(route('boarding.index'))
            ->assertSeeInOrder(['Lalmatia Block D', 'Arif Ahmed', 'Nabil Islam', 'Science Lab'])
            ->assertDontSee('not at a stop on this trip');

        $this->mark('boarded', student: $absent)->assertSessionHas('status');
        $this->mark('absent', $this->dispatcher)->assertSessionHas('status');
    }

    public function test_no_correction_once_handover_is_no_longer_pending(): void
    {
        $this->mark('boarded');

        foreach ([BoardingEvent::HANDOVER_UNATTENDED, BoardingEvent::HANDOVER_VERIFIED] as $handover) {
            BoardingEvent::query()->update(['handover_status' => $handover]);

            $this->mark('absent', $this->dispatcher)->assertSessionHasErrors('boarding');
            $this->assertSame(BoardingEvent::BOARDING_BOARDED, BoardingEvent::sole()->boarding_status);
            $this->actingAs($this->attendant)->get(route('boarding.index'))
                ->assertOk()
                ->assertDontSee(route('boarding.mark', [$this->tripStop, $this->student]));
        }
        $this->assertSame(1, Notification::count());
    }

    public function test_marking_on_the_van_from_the_handover_page_notifies_once(): void
    {
        $this->actingAs($this->attendant)->post(route('handover.board', [$this->trip, $this->student]));
        $this->mark('boarded');
        $this->actingAs($this->attendant)->post(route('handover.board', [$this->trip, $this->student]));

        $this->assertSame(1, Notification::where('type', 'boarding_boarded')->count());
    }

    public function test_a_child_who_was_not_marked_boarded_cannot_be_dropped_off(): void
    {
        foreach (['absent', 'no_show'] as $status) {
            $this->mark($status);

            $this->actingAs($this->attendant)
                ->post(route('handover.verify', BoardingEvent::sole()), ['handover_note' => 'At the gate'])
                ->assertSessionHasErrors('handover');
            $this->assertNull(BoardingEvent::sole()->dropped_off_at);
        }
    }

    public function test_marks_are_refused_unless_the_trip_is_in_progress(): void
    {
        foreach ([Trip::STATUS_SCHEDULED, Trip::STATUS_COMPLETED, Trip::STATUS_CANCELLED] as $status) {
            $this->trip->update(['status' => $status]);
            $this->mark('boarded')->assertSessionHasErrors('boarding');
        }
        $this->assertSame(0, BoardingEvent::count());
        $this->assertSame(0, Notification::count());
    }

    public function test_status_must_be_one_of_the_three_marks(): void
    {
        foreach (['', 'pending', 'dropped'] as $status) {
            $this->mark($status)->assertSessionHasErrors('status');
        }
        $this->assertSame(0, BoardingEvent::count());
    }

    public function test_suspended_and_inactive_students_never_board(): void
    {
        $this->student->update(['status' => Student::STATUS_SUSPENDED]);
        foreach (['boarded', 'absent', 'no_show'] as $status) {
            $this->mark($status)->assertSessionHasErrors('boarding');
        }
        $this->actingAs($this->attendant)->get(route('boarding.index'))
            ->assertSee('Do not board')
            ->assertDontSee(route('boarding.mark', [$this->tripStop, $this->student]));

        $this->student->update(['status' => Student::STATUS_INACTIVE]);
        $this->mark('boarded')->assertSessionHasErrors('boarding');
        $this->assertSame(0, BoardingEvent::count());
        $this->assertSame(0, Notification::count());
    }

    public function test_a_child_suspended_mid_trip_can_still_be_corrected_off_the_van(): void
    {
        $this->mark('boarded');
        $this->student->update(['status' => Student::STATUS_SUSPENDED]);

        $this->mark('no_show', $this->dispatcher)->assertSessionHas('status');
        $this->assertSame(BoardingEvent::BOARDING_NO_SHOW, BoardingEvent::sole()->boarding_status);
    }

    public function test_only_students_of_this_route_and_stop_can_be_marked(): void
    {
        $this->mark('boarded', tripStop: $this->otherTripStop)->assertNotFound();

        $otherRoute = Route::create(['provider_id' => $this->provider->id, 'name' => 'Uttara Line', 'monthly_fee' => 3000, 'is_active' => true]);
        $stranger = $this->makeStudent('Stranger', ['route_id' => $otherRoute->id]);
        $this->mark('boarded', student: $stranger)->assertNotFound();

        $this->assertSame(0, BoardingEvent::count());
    }

    public function test_role_authorization_and_tenant_isolation(): void
    {
        foreach ([User::ROLE_ADMIN, User::ROLE_DRIVER, User::ROLE_GUARDIAN] as $role) {
            $user = $role === User::ROLE_GUARDIAN ? $this->guardianUser : $this->makeUser($this->provider, $role);
            $this->actingAs($user)->get(route('boarding.index'))->assertForbidden();
            $this->mark('boarded', $user)->assertForbidden();
        }

        // The dispatcher may look but not mark.
        $this->actingAs($this->dispatcher)->get(route('boarding.index'))
            ->assertOk()
            ->assertSee('Arif Ahmed')
            ->assertDontSee(route('boarding.mark', [$this->tripStop, $this->student]));
        $this->mark('boarded', $this->dispatcher)->assertForbidden();

        $otherAttendant = $this->makeUser($this->provider, User::ROLE_ATTENDANT);
        $this->mark('boarded', $otherAttendant)->assertForbidden();
        $this->actingAs($otherAttendant)->get(route('boarding.index'))->assertDontSee('Arif Ahmed');
        $this->actingAs($otherAttendant)->get(route('boarding.index', ['trip' => $this->trip->id]))->assertNotFound();

        $foreignProvider = Provider::create(['name' => 'Beta Transport', 'type' => 'school', 'is_active' => true]);
        foreach ([User::ROLE_ATTENDANT, User::ROLE_DISPATCHER] as $role) {
            $foreign = $this->makeUser($foreignProvider, $role);
            $this->actingAs($foreign)->get(route('boarding.index'))->assertOk()->assertDontSee('Arif Ahmed');
            $this->actingAs($foreign)->get(route('boarding.index', ['trip' => $this->trip->id]))->assertNotFound();
        }
        $this->mark('boarded', $this->makeUser($foreignProvider, User::ROLE_ATTENDANT))->assertNotFound();

        $foreignStudent = $this->makeStudent('Foreign Child', ['provider_id' => $foreignProvider->id]);
        $this->mark('boarded', student: $foreignStudent)->assertNotFound();

        $this->assertSame(0, BoardingEvent::count());
    }

    public function test_planned_absence_is_shown_as_a_hint_without_blocking(): void
    {
        $request = [
            'student_id' => $this->student->id,
            'guardian_id' => $this->guardian->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ];

        // First and last day of the range both count; dates are stored as the date casts store them.
        foreach ([[today(), today()->addDays(2)], [today()->subDays(2), today()]] as [$from, $to]) {
            DB::table('absence_requests')->delete();
            DB::table('absence_requests')->insert($request + ['start_date' => $from, 'end_date' => $to]);
            $this->actingAs($this->attendant)->get(route('boarding.index'))->assertSee('Planned absence');
        }

        DB::table('absence_requests')->update(['status' => 'cancelled']);
        $this->actingAs($this->attendant)->get(route('boarding.index'))->assertDontSee('Planned absence');

        DB::table('absence_requests')->update(['status' => 'active', 'start_date' => today()->addDay(), 'end_date' => today()->addDay()]);
        $this->actingAs($this->attendant)->get(route('boarding.index'))->assertDontSee('Planned absence');

        DB::table('absence_requests')->update(['start_date' => today(), 'end_date' => today()]);
        $this->mark('boarded')->assertSessionHas('status');
    }

    private function mark(string $status, ?User $user = null, ?Student $student = null, ?TripStop $tripStop = null)
    {
        return $this->actingAs($user ?? $this->attendant)->post(
            route('boarding.mark', [$tripStop ?? $this->tripStop, $student ?? $this->student]),
            // Dispatch must say why when taking a child off the van; attendants send no reason.
            ['status' => $status] + ($user?->is($this->dispatcher) ? ['reason' => 'Driver confirmed by phone'] : []),
        );
    }

    private function makeStudent(string $name, array $attributes = []): Student
    {
        return Student::create($attributes + [
            'provider_id' => $this->provider->id,
            'route_id' => $this->route->id,
            'stop_id' => $this->stop->id,
            'name' => $name,
            'status' => Student::STATUS_ACTIVE,
        ]);
    }

    private function makeUser(Provider $provider, string $role): User
    {
        static $n = 0;
        $n++;

        return User::create([
            'provider_id' => $provider->id,
            'name' => ucfirst($role)." {$n}",
            'email' => "{$role}{$n}@test.example",
            'phone' => '017'.random_int(10000000, 99999999),
            'password' => 'password',
            'role' => $role,
            'is_active' => true,
        ]);
    }
}
