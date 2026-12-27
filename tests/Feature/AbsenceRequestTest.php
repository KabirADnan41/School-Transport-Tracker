<?php

namespace Tests\Feature;

use App\Models\AbsenceRequest;
use App\Models\BoardingEvent;
use App\Models\Guardian;
use App\Models\Provider;
use App\Models\Route;
use App\Models\Student;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * SRS F12: a guardian marks their own child absent for a date or date range before a
 * cut-off time; the child appears as absent on the attendant's list.
 */
class AbsenceRequestTest extends TestCase
{
    use RefreshDatabase;

    private Provider $providerA;
    private Provider $providerB;
    private User $guardianUser;
    private User $coGuardianUser;
    private User $otherGuardianUser;
    private User $guardianUserB;
    private User $dispatcherA;
    private User $attendantA;
    private Guardian $guardian;
    private Student $child;
    private Student $sibling;
    private Student $otherChild;
    private Student $childB;
    private Trip $trip;

    protected function setUp(): void
    {
        parent::setUp();

        config(['transport.absence.cutoff_time' => '06:00', 'transport.absence.max_days' => 30]);
        $this->setNow('2026-11-29 05:00:00');

        $this->providerA = Provider::create(['name' => 'Alpha Transport', 'type' => 'school', 'is_active' => true]);
        $this->providerB = Provider::create(['name' => 'Beta Transport', 'type' => 'school', 'is_active' => true]);

        $this->dispatcherA = $this->makeUser($this->providerA, User::ROLE_DISPATCHER, 'dispatch-a');
        $this->attendantA = $this->makeUser($this->providerA, User::ROLE_ATTENDANT, 'attendant-a');
        $this->guardianUser = $this->makeUser($this->providerA, User::ROLE_GUARDIAN, 'guardian-a');
        $this->coGuardianUser = $this->makeUser($this->providerA, User::ROLE_GUARDIAN, 'co-guardian-a');
        $this->otherGuardianUser = $this->makeUser($this->providerA, User::ROLE_GUARDIAN, 'other-guardian-a');
        $this->guardianUserB = $this->makeUser($this->providerB, User::ROLE_GUARDIAN, 'guardian-b');

        $route = Route::create(['provider_id' => $this->providerA->id, 'name' => 'Dhanmondi Line', 'monthly_fee' => 3500, 'is_active' => true]);

        $this->child = $this->makeStudent($this->providerA, 'Arif Ahmed', $route);
        $this->sibling = $this->makeStudent($this->providerA, 'Sami Ahmed', $route);
        $this->otherChild = $this->makeStudent($this->providerA, 'Nadia Khan', $route);
        $this->childB = $this->makeStudent($this->providerB, 'Beta Child');

        $this->guardian = $this->makeGuardian($this->guardianUser, $this->child, $this->sibling);
        $this->makeGuardian($this->coGuardianUser, $this->child);
        $this->makeGuardian($this->otherGuardianUser, $this->otherChild);
        $this->makeGuardian($this->guardianUserB, $this->childB);

        $vehicle = Vehicle::create([
            'provider_id' => $this->providerA->id,
            'registration_number' => 'DHAKA-11-2345',
            'capacity' => 30,
            'fitness_expiry_date' => '2027-12-31',
            'status' => Vehicle::STATUS_ACTIVE,
        ]);

        $this->trip = Trip::create([
            'provider_id' => $this->providerA->id,
            'route_id' => $route->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $this->makeUser($this->providerA, User::ROLE_DRIVER, 'driver-a')->id,
            'attendant_id' => $this->attendantA->id,
            'trip_date' => today(),
            'shift' => Trip::SHIFT_MORNING,
            'status' => Trip::STATUS_IN_PROGRESS,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_guardian_marks_own_child_absent_and_it_takes_effect_immediately(): void
    {
        $this->actingAs($this->guardianUser)
            ->post(route('absences.store'), $this->payload('2026-11-30', '2026-12-02', reason: ' Fever '))
            ->assertRedirect(route('absences.index'))
            ->assertSessionHas('status');

        $absence = AbsenceRequest::sole();
        $this->assertSame(AbsenceRequest::STATUS_ACTIVE, $absence->status);
        $this->assertSame($this->guardian->id, $absence->guardian_id);
        $this->assertSame('2026-11-30', $absence->start_date->toDateString());
        $this->assertSame('2026-12-02', $absence->end_date->toDateString());
        $this->assertSame('Fever', $absence->reason);

        foreach (['2026-11-29' => false, '2026-11-30' => true, '2026-12-02' => true, '2026-12-03' => false] as $date => $absent) {
            $this->assertSame($absent, AbsenceRequest::effectiveOn($date)->exists(), $date);
        }
    }

    public function test_an_empty_end_date_means_a_single_day(): void
    {
        $this->actingAs($this->guardianUser)
            ->post(route('absences.store'), $this->payload('2026-11-30', ''))
            ->assertSessionHasNoErrors();

        $this->assertSame('2026-11-30', AbsenceRequest::sole()->end_date->toDateString());
    }

    public function test_dates_are_validated(): void
    {
        $cases = [
            'past date' => [$this->payload('2026-11-28'), 'start_date'],
            'end before start' => [$this->payload('2026-12-02', '2026-12-01'), 'end_date'],
            'too long' => [$this->payload('2026-12-01', '2026-12-31'), 'end_date'],
            'missing start' => [$this->payload(''), 'start_date'],
            'not a date' => [$this->payload('next week'), 'start_date'],
            'long reason' => [$this->payload('2026-12-01', reason: str_repeat('a', 256)), 'reason'],
        ];

        foreach ($cases as $name => [$payload, $field]) {
            $this->actingAs($this->guardianUser)
                ->post(route('absences.store'), $payload)
                ->assertSessionHasErrors($field, null, 'default');

            $this->assertSame(0, AbsenceRequest::count(), $name);
            session()->forget('errors');
        }

        $this->actingAs($this->guardianUser)
            ->post(route('absences.store'), $this->payload('2026-12-01', '2026-12-30')) // exactly 30 days
            ->assertSessionHasNoErrors();
    }

    public function test_today_is_accepted_only_before_the_cut_off(): void
    {
        $this->setNow('2026-11-29 06:00:00');

        $this->actingAs($this->guardianUser)
            ->post(route('absences.store'), $this->payload('2026-11-29', '2026-12-01'))
            ->assertSessionHasErrors('start_date');
        $this->assertSame(0, AbsenceRequest::count());

        $this->actingAs($this->guardianUser)
            ->post(route('absences.store'), $this->payload('2026-11-30'))
            ->assertSessionHasNoErrors();

        $this->setNow('2026-11-29 05:59:59');
        $this->actingAs($this->guardianUser)
            ->post(route('absences.store'), $this->payload('2026-11-29'))
            ->assertSessionHasNoErrors();
        $this->assertSame(2, AbsenceRequest::count());
    }

    public function test_the_cut_off_is_read_from_config_in_dhaka_time(): void
    {
        $this->assertSame('Asia/Dhaka', config('app.timezone'));

        // 00:30 UTC is 06:30 in Dhaka: too late for the default 06:00, fine for 07:00.
        Carbon::setTestNow(Carbon::parse('2026-11-29 00:30:00', 'UTC'));
        CarbonImmutable::setTestNow(Carbon::getTestNow());

        $this->actingAs($this->guardianUser)
            ->post(route('absences.store'), $this->payload('2026-11-29'))
            ->assertSessionHasErrors('start_date');

        config(['transport.absence.cutoff_time' => '07:00']);
        session()->forget('errors');

        $this->actingAs($this->guardianUser)
            ->post(route('absences.store'), $this->payload('2026-11-29'))
            ->assertSessionHasNoErrors();
    }

    public function test_overlapping_ranges_for_the_same_child_are_rejected(): void
    {
        $this->makeAbsence($this->child, '2026-12-05', '2026-12-10');

        foreach ([['2026-12-05', '2026-12-10'], ['2026-12-01', '2026-12-05'], ['2026-12-10', '2026-12-12'], ['2026-12-07', ''], ['2026-12-01', '2026-12-20']] as [$start, $end]) {
            // The other linked guardian is held to the same rule.
            $this->actingAs($this->coGuardianUser)
                ->post(route('absences.store'), $this->payload($start, $end))
                ->assertSessionHasErrors('start_date');
        }
        $this->assertSame(1, AbsenceRequest::count());
        session()->forget('errors');

        foreach ([$this->payload('2026-12-04'), $this->payload('2026-12-11'), $this->payload('2026-12-07', child: $this->sibling)] as $payload) {
            $this->actingAs($this->guardianUser)->post(route('absences.store'), $payload)->assertSessionHasNoErrors();
        }
        $this->assertSame(4, AbsenceRequest::count());
    }

    public function test_a_cancelled_request_frees_its_dates(): void
    {
        $this->makeAbsence($this->child, '2026-12-05', '2026-12-10', AbsenceRequest::STATUS_CANCELLED);

        $this->actingAs($this->guardianUser)
            ->post(route('absences.store'), $this->payload('2026-12-05'))
            ->assertSessionHasNoErrors();
        $this->assertFalse(AbsenceRequest::effectiveOn('2026-12-06')->exists());
    }

    public function test_guardian_cancels_a_future_request_before_the_cut_off(): void
    {
        $absence = $this->makeAbsence($this->child, '2026-11-29', '2026-12-01');

        $this->actingAs($this->coGuardianUser)
            ->post(route('absences.cancel', $absence))
            ->assertRedirect(route('absences.index'))
            ->assertSessionHas('status');

        $this->assertSame(AbsenceRequest::STATUS_CANCELLED, $absence->fresh()->status);

        $this->actingAs($this->guardianUser)
            ->post(route('absences.cancel', $absence))
            ->assertSessionHasErrors('absence');
    }

    public function test_cancelling_never_changes_boarding_history(): void
    {
        $past = \App\Models\BoardingEvent::create(['trip_id' => $this->trip->id, 'student_id' => $this->child->id, 'boarding_status' => 'boarded', 'handover_status' => 'pending', 'boarded_at' => now()]);
        $before = $past->fresh()->getAttributes();

        $this->actingAs($this->guardianUser)->post(route('absences.cancel', $this->makeAbsence($this->child, '2026-12-10', '2026-12-11')))->assertSessionHas('status');

        $this->assertSame($before, $past->fresh()->getAttributes());
        $this->assertSame(1, \App\Models\BoardingEvent::count());
    }

    public function test_a_request_cannot_be_cancelled_after_the_cut_off_of_its_first_day(): void
    {
        $today = $this->makeAbsence($this->child, '2026-11-29', '2026-12-01');
        $started = $this->makeAbsence($this->sibling, '2026-11-27', '2026-12-05');
        $this->setNow('2026-11-29 06:00:00');

        foreach ([$today, $started] as $absence) {
            $this->actingAs($this->guardianUser)
                ->post(route('absences.cancel', $absence))
                ->assertSessionHasErrors('absence');
            $this->assertSame(AbsenceRequest::STATUS_ACTIVE, $absence->fresh()->status);
        }
    }

    public function test_guardians_only_act_on_their_own_linked_children(): void
    {
        $absence = $this->makeAbsence($this->child, '2026-12-05', '2026-12-05');

        foreach ([$this->otherChild, $this->childB] as $notMine) {
            $this->actingAs($this->guardianUser)
                ->post(route('absences.store'), $this->payload('2026-12-08', child: $notMine))
                ->assertNotFound();
        }
        $this->assertSame(1, AbsenceRequest::count());

        foreach ([$this->otherGuardianUser, $this->guardianUserB] as $stranger) {
            $this->actingAs($stranger)->post(route('absences.cancel', $absence))->assertNotFound();
        }
        $this->assertSame(AbsenceRequest::STATUS_ACTIVE, $absence->fresh()->status);
    }

    public function test_only_guardians_may_write_and_other_roles_are_refused(): void
    {
        $absence = $this->makeAbsence($this->child, '2026-12-05', '2026-12-05');

        foreach ([User::ROLE_ADMIN, User::ROLE_DRIVER, User::ROLE_ATTENDANT, User::ROLE_DISPATCHER] as $role) {
            $user = $this->makeUser($this->providerA, $role, "refused-{$role}");

            $this->actingAs($user)->post(route('absences.store'), $this->payload('2026-12-08'))->assertForbidden();
            $this->actingAs($user)->post(route('absences.cancel', $absence))->assertForbidden();

            if ($role !== User::ROLE_DISPATCHER) {
                $this->actingAs($user)->get(route('absences.index'))->assertForbidden();
            }
        }
    }

    public function test_the_list_shows_only_what_the_viewer_may_see(): void
    {
        $this->makeAbsence($this->child, '2026-12-05', '2026-12-05');
        $this->makeAbsence($this->otherChild, '2026-12-06', '2026-12-06');
        $this->makeAbsence($this->childB, '2026-12-07', '2026-12-07');

        $this->actingAs($this->guardianUser)->get(route('absences.index'))
            ->assertOk()
            ->assertSee('5 Dec 2026')
            ->assertDontSee('Nadia Khan')
            ->assertDontSee('Beta Child')
            ->assertSee('Report absence');

        // Dispatchers have a read-only view of their own provider (linked from their dashboard).
        $this->actingAs($this->dispatcherA)->get(route('absences.index'))
            ->assertOk()
            ->assertSee('Arif Ahmed')
            ->assertSee('Nadia Khan')
            ->assertDontSee('Beta Child')
            ->assertDontSee('Report absence');
    }

    public function test_attendant_list_flags_a_child_absent_on_the_trip_date_only(): void
    {
        $this->makeAbsence($this->child, '2026-11-29', '2026-11-29');
        $this->makeAbsence($this->sibling, '2026-11-30', '2026-11-30');
        $this->makeAbsence($this->otherChild, '2026-11-29', '2026-11-29', AbsenceRequest::STATUS_CANCELLED);

        $response = $this->actingAs($this->attendantA)->get(route('handover.index'))->assertOk();

        $this->assertSame([$this->child->id], $response->viewData('unboardedByTrip')[$this->trip->id]['absentIds']);
        $response->assertSee('Absent (reported by guardian)');
        $this->assertSame(1, substr_count($response->getContent(), 'Absent (reported by guardian)'));
    }

    public function test_an_absent_child_who_turns_up_can_still_board_with_a_warning(): void
    {
        $this->makeAbsence($this->child, '2026-11-29', '2026-11-29');

        $this->actingAs($this->attendantA)
            ->post(route('handover.board', [$this->trip, $this->child]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn (string $status) => str_contains($status, 'reported absent'));
        $this->assertSame(BoardingEvent::BOARDING_BOARDED, BoardingEvent::where('student_id', $this->child->id)->sole()->boarding_status);

        $this->actingAs($this->attendantA)
            ->post(route('handover.board', [$this->trip, $this->sibling]))
            ->assertSessionHas('status', fn (string $status) => ! str_contains($status, 'reported absent'));
    }

    private function setNow(string $dhakaTime): void
    {
        Carbon::setTestNow(Carbon::parse($dhakaTime, 'Asia/Dhaka'));
        CarbonImmutable::setTestNow(Carbon::getTestNow());
    }

    private function payload(string $start, string $end = '', ?Student $child = null, ?string $reason = null): array
    {
        return ['student_id' => ($child ?? $this->child)->id, 'start_date' => $start, 'end_date' => $end, 'reason' => $reason];
    }

    private function makeAbsence(Student $student, string $start, string $end, string $status = AbsenceRequest::STATUS_ACTIVE): AbsenceRequest
    {
        return AbsenceRequest::create([
            'student_id' => $student->id,
            'guardian_id' => $student->guardians()->firstOrFail()->id,
            'start_date' => $start,
            'end_date' => $end,
            'status' => $status,
        ]);
    }

    private function makeUser(Provider $provider, string $role, string $slug): User
    {
        return User::create([
            'provider_id' => $provider->id,
            'role' => $role,
            'name' => ucfirst($slug),
            'email' => "{$slug}@test.example",
            'password' => 'password',
        ]);
    }

    private function makeStudent(Provider $provider, string $name, ?Route $route = null): Student
    {
        return Student::create([
            'provider_id' => $provider->id,
            'route_id' => $route?->id,
            'name' => $name,
            'grade' => '5',
            'status' => Student::STATUS_ACTIVE,
        ]);
    }

    private function makeGuardian(User $user, Student ...$children): Guardian
    {
        $guardian = Guardian::create(['user_id' => $user->id, 'provider_id' => $user->provider_id]);
        $guardian->students()->attach(array_map(fn (Student $child) => $child->id, $children));

        return $guardian;
    }
}
