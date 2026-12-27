<?php

namespace Tests\Feature;

use App\Models\AbsenceRequest;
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
use App\Services\HandoverService;
use App\Services\TripService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * SRS F13: Head-count reconciliation. The children dropped off must be the children
 * who boarded; on a mismatch the trip cannot be closed and a missing-child alert
 * lists the unaccounted children.
 */
class ReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private Provider $provider;
    private User $dispatcher;
    private User $attendant;
    private User $driver;
    private Route $route;
    private Stop $stop;
    private Trip $trip;
    private Student $arif;
    private Student $bina;
    private Guardian $arifGuardian;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = Provider::create(['name' => 'Alpha Transport', 'type' => 'school', 'is_active' => true]);
        $this->dispatcher = $this->makeUser(User::ROLE_DISPATCHER, 'Dana Dispatch');
        $this->attendant = $this->makeUser(User::ROLE_ATTENDANT, 'Amy Attendant');
        $this->driver = $this->makeUser(User::ROLE_DRIVER, 'Dan Driver');

        $this->stop = Stop::create(['provider_id' => $this->provider->id, 'name' => 'Lalmatia', 'latitude' => 23.758, 'longitude' => 90.368]);
        $this->route = Route::create(['provider_id' => $this->provider->id, 'name' => 'Dhanmondi Line', 'monthly_fee' => 3500, 'is_active' => true]);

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
            'driver_id' => $this->driver->id,
            'attendant_id' => $this->attendant->id,
            'trip_date' => today(),
            'shift' => Trip::SHIFT_AFTERNOON,
            'status' => Trip::STATUS_IN_PROGRESS,
            'started_at' => now()->subMinutes(30),
        ]);
        $this->trip->tripStops()->create(['stop_id' => $this->stop->id, 'stop_order' => 1, 'arrived_at' => now()->subMinutes(5)]);

        $this->arif = $this->makeStudent('Arif Ahmed');
        $this->bina = $this->makeStudent('Bina Karim');

        $guardianUser = $this->makeUser(User::ROLE_GUARDIAN, 'Gina Guardian');
        $this->arifGuardian = Guardian::create(['user_id' => $guardianUser->id, 'provider_id' => $this->provider->id]);
        $this->arifGuardian->students()->attach($this->arif);
    }

    public function test_trip_cannot_be_closed_while_a_boarded_child_has_no_drop_off_and_alert_is_kept(): void
    {
        $this->board($this->arif, dropped: true);
        $this->board($this->bina);

        $this->actingAs($this->driver)
            ->from(route('trips.drive', $this->trip))
            ->post(route('trips.complete', $this->trip))
            ->assertRedirect(route('trips.drive', $this->trip))
            ->assertSessionHasErrors('trip');

        $this->assertSame(Trip::STATUS_IN_PROGRESS, $this->trip->fresh()->status);
        $this->assertNull($this->trip->fresh()->ended_at);

        // The alert is committed even though the close was refused.
        $alert = $this->mismatchAlerts()->sole();
        $this->assertSame(Alert::STATUS_OPEN, $alert->status);
        $this->assertSame(Alert::SEVERITY_CRITICAL, $alert->severity);
        $this->assertStringContainsString('Bina Karim', $alert->message);
        $this->assertStringNotContainsString('Arif Ahmed', $alert->message);

        $this->assertSame(1, Notification::where('user_id', $this->dispatcher->id)->where('type', 'headcount_mismatch')->count());
        $this->assertSame(0, Notification::where('user_id', $this->arifGuardian->user_id)->count());

        $this->actingAs($this->dispatcher)->get(route('alerts.index'))->assertOk()->assertSee('Missing child')->assertSee('Bina Karim');
    }

    public function test_refusal_is_shown_on_both_pages_with_an_end_trip_button(): void
    {
        $this->board($this->bina);

        foreach ([[$this->driver, 'trips.drive'], [$this->attendant, 'trips.show']] as [$user, $page]) {
            $this->actingAs($user)
                ->from(route($page, $this->trip))
                ->followingRedirects()
                ->post(route('trips.complete', $this->trip))
                ->assertOk()
                ->assertSee('Trip not closed')
                ->assertSee('Bina Karim')
                ->assertSee('End trip');
        }

        $this->assertSame(1, $this->mismatchAlerts()->count());
    }

    public function test_a_child_still_on_the_van_cannot_be_deleted(): void
    {
        \App\Models\BoardingEvent::create(['trip_id' => $this->trip->id, 'student_id' => $this->arif->id, 'boarding_status' => 'boarded', 'handover_status' => 'pending', 'boarded_at' => now()]);

        $this->actingAs($this->dispatcher)->from(route('students.index'))->delete(route('students.destroy', $this->arif))
            ->assertSessionHasErrors('student');

        $this->assertDatabaseHas('students', ['id' => $this->arif->id]);
    }

    public function test_same_count_but_different_children_is_still_a_mismatch(): void
    {
        $this->board($this->arif); // boarded, never dropped off
        $this->event($this->bina, [ // dropped off, never boarded
            'boarding_status' => BoardingEvent::BOARDING_ABSENT,
            'handover_status' => BoardingEvent::HANDOVER_VERIFIED,
            'dropped_off_at' => now(),
        ]);

        $this->endTrip()->assertSessionHasErrors('trip');

        $message = $this->mismatchAlerts()->sole()->message;
        $this->assertStringContainsString('Arif Ahmed', $message);
        $this->assertStringContainsString('never boarded: Bina Karim.', $message);
        $this->assertSame(Trip::STATUS_IN_PROGRESS, $this->trip->fresh()->status);
    }

    public function test_one_open_alert_is_refreshed_then_resolved_and_the_trip_closes(): void
    {
        $arif = $this->board($this->arif);

        $this->endTrip()->assertSessionHasErrors('trip');
        $alert = $this->mismatchAlerts()->sole();
        $alert->acknowledge();

        // A child boarding after the refusal is added to the same alert.
        $this->actingAs($this->attendant)->post(route('handover.board', [$this->trip, $this->bina]))->assertSessionHas('status');
        $this->endTrip()->assertSessionHasErrors('trip');
        $this->assertStringContainsString('Bina Karim', $this->mismatchAlerts()->sole()->message);

        $this->handOver($arif);
        $alert = $this->mismatchAlerts()->sole();
        $this->assertStringNotContainsString('Arif Ahmed', $alert->message);
        $this->assertSame(Alert::STATUS_ACKNOWLEDGED, $alert->status);

        $this->handOver(BoardingEvent::where('student_id', $this->bina->id)->sole());
        $this->assertSame(Alert::STATUS_RESOLVED, $this->mismatchAlerts()->sole()->status);

        $this->endTrip()->assertSessionHas('status', 'Trip completed.');
        $this->assertSame(Trip::STATUS_COMPLETED, $this->trip->fresh()->status);
    }

    public function test_dispatchers_are_told_about_a_newly_missing_child_but_not_on_every_retry(): void
    {
        $sent = fn () => Notification::where('user_id', $this->dispatcher->id)->where('type', 'headcount_mismatch')->count();
        $arif = $this->board($this->arif);
        $this->endTrip();
        $this->endTrip();
        $this->assertSame(1, $sent());

        // Bina boards after the refusal, and the handover silently refreshes the alert before the retry.
        $this->actingAs($this->attendant)->post(route('handover.board', [$this->trip, $this->bina]));
        $this->handOver($arif);
        $this->assertSame(1, $sent());

        $this->endTrip();
        $this->endTrip();
        $this->assertSame(2, $sent());
    }

    public function test_manually_resolving_the_alert_does_not_unblock_the_trip(): void
    {
        $this->board($this->arif);
        $this->endTrip();
        $this->mismatchAlerts()->sole()->resolve();

        $this->endTrip()->assertSessionHasErrors('trip');

        $this->assertSame(1, $this->mismatchAlerts()->where('status', Alert::STATUS_OPEN)->count());
        $this->assertSame(Trip::STATUS_IN_PROGRESS, $this->trip->fresh()->status);
    }

    public function test_open_unattended_case_blocks_closing_until_handover(): void
    {
        $event = $this->board($this->arif);
        $this->event($this->bina, ['boarding_status' => BoardingEvent::BOARDING_ABSENT]); // every expected child needs a mark
        $this->actingAs($this->attendant)->post(route('handover.unattended', $event))->assertSessionHas('status');

        $this->endTrip()->assertSessionHasErrors('trip');
        $this->assertStringContainsString('Arif Ahmed', $this->mismatchAlerts()->sole()->message);

        $this->handOver($event);
        $this->endTrip()->assertSessionHas('status');
        $this->assertSame(Trip::STATUS_COMPLETED, $this->trip->fresh()->status);
    }

    public function test_a_planned_absence_alone_does_not_account_for_a_child_until_marked_absent(): void
    {
        $arif = $this->board($this->arif);
        $this->event($this->bina, ['boarding_status' => BoardingEvent::BOARDING_ABSENT]);
        $chitra = $this->makeStudent('Chitra Das');
        $this->event($chitra, []);
        $this->plannedAbsence($chitra);

        $this->handOver($arif); // a handover alone never creates a mismatch alert
        $this->assertSame(0, $this->mismatchAlerts()->count());

        $this->endTrip()->assertSessionHasErrors('trip');
        $this->assertStringContainsString('Chitra Das', $this->mismatchAlerts()->sole()->message);

        // The hint stays, and marking the reported child absent is one tap: no confirm box.
        $this->actingAs($this->attendant)->get(route('boarding.index'))
            ->assertSee('Planned absence')
            ->assertDontSee("Mark Chitra Das as Absent?")
            ->assertSee("Mark Chitra Das as No-show?");

        $this->mark($chitra, 'absent');
        $this->endTrip()->assertSessionHas('status');
        $this->assertSame(Trip::STATUS_COMPLETED, $this->trip->fresh()->status);
    }

    public function test_starting_snapshots_expected_riders_and_an_unmarked_child_blocks_closing(): void
    {
        $this->makeStudent('Sara Suspended')->update(['status' => Student::STATUS_SUSPENDED]);
        $this->makeStudent('Ivan Inactive')->update(['status' => Student::STATUS_INACTIVE]);
        $offTrip = Stop::create(['provider_id' => $this->provider->id, 'name' => 'Off', 'latitude' => 23.7, 'longitude' => 90.3]);
        $omar = $this->makeStudent('Omar Offstop');
        $omar->update(['stop_id' => $offTrip->id]);
        $nadia = $this->makeStudent('Nadia Nostop');
        $nadia->update(['stop_id' => null]);

        $this->startFresh();

        $this->assertNotNull($this->trip->fresh()->roster_taken_at);
        $this->assertEqualsCanonicalizing([$this->arif->id, $this->bina->id, $omar->id, $nadia->id], $this->trip->boardingEvents()->pluck('student_id')->all());
        $this->assertSame(4, $this->trip->boardingEvents()->where('boarding_status', BoardingEvent::BOARDING_PENDING)->count());
        $this->mark($omar, 'absent');
        $this->mark($nadia, 'absent');

        $this->mark($this->arif, 'absent');
        $this->actingAs($this->attendant)->get(route('trips.arrival', $this->trip))
            ->assertSee('Not marked boarded, absent or no-show')->assertSee('Bina Karim')->assertDontSee('Arif Ahmed');
        $this->endTrip()->assertSessionHasErrors('trip');

        $message = $this->mismatchAlerts()->sole()->message;
        $this->assertStringContainsString('Bina Karim', $message);
        $this->assertStringNotContainsString('Arif Ahmed', $message);
        $this->assertSame(Trip::STATUS_IN_PROGRESS, $this->trip->fresh()->status);

        $this->mark($this->bina, 'no_show');
        $this->assertSame(Alert::STATUS_RESOLVED, $this->mismatchAlerts()->sole()->status);
    }

    public function test_every_child_absent_no_show_or_dropped_off_closes_the_trip(): void
    {
        $chitra = $this->makeStudent('Chitra Das');
        $this->startFresh();

        $this->mark($this->arif, 'boarded');
        $this->mark($this->bina, 'absent');
        $this->mark($chitra, 'no_show');
        $this->endTrip()->assertSessionHasErrors('trip');
        $this->handOver(BoardingEvent::where('student_id', $this->arif->id)->sole());

        $this->endTrip()->assertSessionHas('status', 'Trip completed.');
    }

    public function test_an_empty_roster_is_taken_and_the_trip_closes(): void
    {
        Student::query()->update(['route_id' => null]);
        $this->startFresh();

        $this->assertNotNull($this->trip->fresh()->roster_taken_at);
        $this->assertSame(0, BoardingEvent::count());
        $this->endTrip()->assertSessionHas('status', 'Trip completed.');
    }

    public function test_a_running_trip_without_a_roster_cannot_close_silently(): void
    {
        $this->assertNull($this->trip->roster_taken_at);

        $this->endTrip()->assertSessionHasErrors('trip');

        // The roster is kept although the close was refused.
        $this->assertNotNull($this->trip->fresh()->roster_taken_at);
        $this->assertSame(2, $this->trip->boardingEvents()->count());
        $message = $this->mismatchAlerts()->sole()->message;
        $this->assertStringContainsString('Arif Ahmed', $message);
        $this->assertStringContainsString('Bina Karim', $message);
    }

    public function test_the_first_mark_on_a_trip_without_a_roster_takes_it(): void
    {
        $this->mark($this->arif, 'absent');

        $this->assertNotNull($this->trip->fresh()->roster_taken_at);
        $this->assertSame(2, $this->trip->boardingEvents()->count());
    }

    public function test_later_enrolment_or_route_change_does_not_alter_a_taken_roster(): void
    {
        $this->startFresh();
        $late = $this->makeStudent('Lima Late');
        $this->bina->update(['route_id' => null, 'stop_id' => null]);

        $this->mark($this->arif, 'absent');
        $this->endTrip()->assertSessionHasErrors('trip');

        $message = $this->mismatchAlerts()->sole()->message;
        $this->assertStringContainsString('Bina Karim', $message);
        $this->assertStringNotContainsString('Lima Late', $message);
        $this->assertSame(2, $this->trip->boardingEvents()->count());

        // A child genuinely added to the van can still be marked, and is then counted.
        $this->mark($late, 'boarded');
        $this->mark($this->bina->fresh(), 'no_show');
        $this->endTrip()->assertSessionHasErrors('trip');
        $this->assertStringContainsString('Lima Late', $this->mismatchAlerts()->sole()->message);
    }

    public function test_repeating_a_mark_changes_and_sends_nothing(): void
    {
        $this->startFresh();
        $this->mark($this->arif, 'absent');
        $this->mark($this->arif, 'absent');

        $this->assertSame(1, $this->trip->boardingEvents()->where('student_id', $this->arif->id)->count());
        $this->assertSame(1, Notification::where('user_id', $this->arifGuardian->user_id)->where('type', 'boarding_absent')->count());
    }

    public function test_unmarked_roster_children_stay_on_the_handover_page_and_can_be_marked_on_van(): void
    {
        $this->startFresh();

        $this->actingAs($this->attendant)->get(route('handover.index'))->assertOk()
            ->assertSee(route('handover.board', [$this->trip, $this->arif]));

        $this->actingAs($this->attendant)->post(route('handover.board', [$this->trip, $this->arif]))->assertSessionHas('status');
        $this->assertSame(BoardingEvent::BOARDING_BOARDED, $this->trip->boardingEvents()->where('student_id', $this->arif->id)->value('boarding_status'));
    }

    public function test_an_unmarked_child_on_a_running_trip_cannot_be_deleted(): void
    {
        $this->startFresh();

        $this->actingAs($this->dispatcher)->from(route('students.index'))->delete(route('students.destroy', $this->arif))
            ->assertSessionHasErrors('student');

        $this->assertDatabaseHas('students', ['id' => $this->arif->id]);
    }

    public function test_boarding_rechecks_trip_status_under_lock(): void
    {
        $stale = Trip::find($this->trip->id);
        Trip::whereKey($this->trip->id)->update(['status' => Trip::STATUS_COMPLETED]);

        $this->expectException(DomainException::class);
        app(HandoverService::class)->markBoardedOnVan($stale, $this->arif, $this->attendant);
    }

    public function test_guardian_never_sees_another_childs_name_in_trip_alerts(): void
    {
        $this->board($this->arif, dropped: true);
        $event = $this->board($this->bina);
        $this->actingAs($this->attendant)->post(route('handover.unattended', $event));
        $this->endTrip();
        $this->flushSession(); // drop the dispatcher's flashed refusal

        $this->actingAs($this->arifGuardian->user)->get(route('trips.show', $this->trip))
            ->assertOk()
            ->assertDontSee('Bina Karim');

        $this->actingAs($this->dispatcher)->get(route('trips.show', $this->trip))->assertSee('Bina Karim');
    }

    public function test_morning_drop_off_is_recorded_per_child_from_the_arrival_page(): void
    {
        $this->trip->update(['shift' => Trip::SHIFT_MORNING]);
        $arif = $this->board($this->arif);
        $bina = $this->board($this->bina);

        $this->actingAs($this->attendant)->get(route('trips.show', $this->trip))->assertSee(route('trips.arrival', $this->trip));

        $this->actingAs($this->attendant)->get(route('trips.arrival', $this->trip))
            ->assertOk()
            ->assertSee('Arif Ahmed')
            ->assertSee(route('handover.verify', $arif))
            ->assertSee(route('handover.verify', $bina))
            ->assertSee("confirm('Record that Arif Ahmed has left the van?')", false);

        // The morning form is F14's school drop-off: no guardian PIN exists at the school gate.
        $this->actingAs($this->attendant)->get(route('trips.arrival', $this->trip))
            ->assertSee('name="school_drop" value="1"', false);
        $this->actingAs($this->dispatcher)->get(route('trips.arrival', $this->trip))
            ->assertDontSee('name="school_drop"', false);

        // Opening the page records nothing, and a form without a note is refused.
        $this->assertNull($arif->fresh()->dropped_off_at);
        $this->actingAs($this->attendant)->post(route('handover.verify', $arif), ['school_drop' => 1])->assertSessionHasErrors('handover_note');

        $this->handOver($arif);
        $this->assertNull($bina->fresh()->dropped_off_at);
        $this->endTrip()->assertSessionHasErrors('trip');

        $this->handOver($bina);
        $this->actingAs($this->attendant)->get(route('trips.arrival', $this->trip))->assertSee('Everyone who boarded is accounted for');
        $this->endTrip()->assertSessionHas('status');
    }

    public function test_arrival_page_is_limited_to_the_trips_attendant_and_the_providers_dispatcher(): void
    {
        $this->actingAs($this->dispatcher)->get(route('trips.arrival', $this->trip))->assertOk();

        $others = [
            $this->makeUser(User::ROLE_ATTENDANT, 'Eve Attendant'),
            $this->makeUser(User::ROLE_ADMIN, 'Alice Admin'),
            $this->driver,
            $this->arifGuardian->user,
        ];
        foreach ($others as $user) {
            $this->actingAs($user)->get(route('trips.arrival', $this->trip))->assertForbidden();
        }

        $this->provider = Provider::create(['name' => 'Beta Transport', 'type' => 'school', 'is_active' => true]);
        foreach ([User::ROLE_DISPATCHER, User::ROLE_ATTENDANT] as $role) {
            $this->actingAs($this->makeUser($role, "Foreign {$role}"))->get(route('trips.arrival', $this->trip))->assertNotFound();
        }
    }

    public function test_a_child_whose_stop_is_not_on_the_trip_can_be_marked_and_handed_over(): void
    {
        $this->trip->update(['shift' => Trip::SHIFT_MORNING]);
        $omar = $this->offStopStudent('Omar Offstop');
        $nadia = $this->makeStudent('Nadia Nostop');
        $nadia->update(['stop_id' => null]);
        $this->startFresh();
        $tripStop = $this->trip->tripStops()->first();

        $this->actingAs($this->attendant)->get(route('boarding.index'))->assertOk()
            ->assertSee('not at a stop on this trip')
            ->assertSee(route('boarding.mark', [$tripStop, $omar]))
            ->assertSee(route('boarding.mark', [$tripStop, $nadia]));

        $this->actingAs($this->attendant)->post(route('boarding.mark', [$tripStop, $omar]), ['status' => 'boarded'])->assertSessionHas('status');
        $this->actingAs($this->attendant)->post(route('boarding.mark', [$tripStop, $nadia]), ['status' => 'no_show'])->assertSessionHas('status');
        $this->mark($this->arif, 'absent');
        $this->mark($this->bina, 'absent');

        $event = BoardingEvent::where('student_id', $omar->id)->sole();
        $this->assertSame((int) $omar->stop_id, (int) $event->stop_id);
        $this->actingAs($this->attendant)->get(route('trips.arrival', $this->trip))->assertSee(route('handover.verify', $event));
        $this->actingAs($this->attendant)->post(route('handover.unattended', $event))->assertSessionHas('status');
        $this->handOver($event);
        $this->endTrip()->assertSessionHas('status', 'Trip completed.');
    }

    public function test_dispatch_can_take_an_off_stop_child_off_the_van(): void
    {
        $omar = $this->offStopStudent('Omar Offstop');
        $this->mark($omar, 'boarded');

        $this->actingAs($this->dispatcher)->post(route('boarding.mark', [$this->trip->tripStops()->first(), $omar]), ['status' => 'absent', 'reason' => 'Parent collected him'])
            ->assertSessionHas('status');
    }

    public function test_a_rostered_child_suspended_or_made_inactive_later_can_still_board_with_a_warning(): void
    {
        $this->startFresh();
        $this->arif->update(['status' => Student::STATUS_SUSPENDED]);
        $this->bina->update(['status' => Student::STATUS_INACTIVE]);
        $tripStop = $this->trip->tripStops()->first();

        $this->actingAs($this->attendant)->get(route('boarding.index'))
            ->assertSee(route('boarding.mark', [$tripStop, $this->arif]))
            ->assertSee(route('boarding.mark', [$tripStop, $this->bina]))
            ->assertDontSee('Do not board');
        $this->actingAs($this->attendant)->get(route('handover.index'))
            ->assertSee(route('handover.board', [$this->trip, $this->arif]))
            ->assertSee(route('handover.board', [$this->trip, $this->bina]));

        $this->actingAs($this->attendant)->post(route('boarding.mark', [$tripStop, $this->arif]), ['status' => 'boarded'])
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'Warning') && str_contains($s, 'suspended'));
        $this->actingAs($this->attendant)->post(route('handover.board', [$this->trip, $this->bina]))
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'Warning') && str_contains($s, 'inactive'));

        $this->assertSame(2, $this->trip->boardingEvents()->where('boarding_status', BoardingEvent::BOARDING_BOARDED)->count());
        $sent = Notification::where('user_id', $this->dispatcher->id)->where('type', 'boarding_not_active')->pluck('body');
        $this->assertCount(2, $sent);
        $this->assertStringContainsString('Arif Ahmed', $sent->implode(' '));
    }

    public function test_a_suspended_child_who_is_not_on_the_roster_stays_refused(): void
    {
        $this->arif->update(['status' => Student::STATUS_SUSPENDED]);
        $this->startFresh();

        $this->actingAs($this->attendant)->post(route('handover.board', [$this->trip, $this->arif]))->assertSessionHasErrors('handover');
        $this->actingAs($this->attendant)->post(route('boarding.mark', [$this->trip->tripStops()->first(), $this->arif]), ['status' => 'boarded'])
            ->assertSessionHasErrors('boarding');

        $this->assertSame(0, $this->trip->boardingEvents()->where('student_id', $this->arif->id)->count());
        $this->assertSame(0, Notification::where('type', 'boarding_not_active')->count());
    }

    public function test_dispatch_marks_the_children_of_a_trip_with_no_attendant(): void
    {
        $chitra = $this->makeStudent('Chitra Das');
        $this->trip->update(['attendant_id' => null]);
        $tripStop = $this->trip->tripStops()->first();

        $this->actingAs($this->dispatcher)->get(route('boarding.index'))->assertOk()
            ->assertSee('No attendant')
            ->assertSee('value="boarded"', false);

        foreach ([[$this->arif, 'boarded'], [$this->bina, 'absent'], [$chitra, 'no_show']] as [$student, $status]) {
            $this->actingAs($this->dispatcher)->post(route('boarding.mark', [$tripStop, $student]), ['status' => $status])
                ->assertSessionHas('status');
        }

        $event = BoardingEvent::where('student_id', $this->arif->id)->sole();
        $this->assertNull($event->attendant_id);
        // F14: a note alone releases no one, even after dispatch itself marks no one at stop.
        $this->actingAs($this->dispatcher)->post(route('handover.verify', $event), ['handover_note' => 'At the gate'])->assertSessionHasErrors('pin');
        $this->assertNull($event->fresh()->dropped_off_at);
        $this->actingAs($this->dispatcher)->post(route('handover.unattended', $event))->assertSessionHas('status');
        $this->actingAs($this->dispatcher)->post(route('handover.verify', $event), ['handover_note' => 'At the gate'])->assertSessionHasErrors('pin');
        // The way out is a replacement attendant, who releases under the normal F14 rules.
        $replacement = $this->makeUser(User::ROLE_ATTENDANT, 'Replacement');
        $this->actingAs($this->dispatcher)->post(route('trips.attendant', $this->trip), ['attendant_id' => $replacement->id])->assertSessionHas('status');
        $pickup = AuthorizedPickup::create([
            'guardian_id' => $this->arifGuardian->id, 'student_id' => $this->arif->id, 'name' => 'Rina Rahman',
            'relation' => 'aunt', 'phone' => '01700000000', 'approval_status' => AuthorizedPickup::STATUS_APPROVED,
        ]);
        $this->actingAs($replacement)->post(route('handover.verify', $event), ['authorized_pickup_id' => $pickup->id])->assertSessionHas('status');
        $this->endTrip()->assertSessionHas('status', 'Trip completed.');
    }

    public function test_dispatch_can_mark_when_the_attendant_was_deactivated_or_changed_role(): void
    {
        $tripStop = $this->trip->tripStops()->first();

        foreach ([[$this->arif, ['is_active' => false]], [$this->bina, ['is_active' => true, 'role' => User::ROLE_DRIVER]]] as [$student, $change]) {
            $this->attendant->update($change);
            $this->actingAs($this->dispatcher)->post(route('boarding.mark', [$tripStop, $student]), ['status' => 'boarded'])
                ->assertSessionHas('status');
        }
    }

    public function test_another_providers_dispatcher_cannot_mark_a_trip_with_no_attendant(): void
    {
        $this->trip->update(['attendant_id' => null]);
        $tripStop = $this->trip->tripStops()->first();
        $arif = $this->arif;
        $this->provider = Provider::create(['name' => 'Beta Transport', 'type' => 'school', 'is_active' => true]);

        $this->actingAs($this->makeUser(User::ROLE_DISPATCHER, 'Foreign Dispatch'))
            ->post(route('boarding.mark', [$tripStop, $arif]), ['status' => 'boarded'])
            ->assertNotFound();

        $this->assertSame(0, BoardingEvent::count());
    }

    private function offStopStudent(string $name): Student
    {
        $stop = Stop::create(['provider_id' => $this->provider->id, 'name' => 'Off Trip', 'latitude' => 23.7, 'longitude' => 90.3]);
        $student = $this->makeStudent($name);
        $student->update(['stop_id' => $stop->id]);

        return $student;
    }

    private function startFresh(): void
    {
        config(['transport.require_checklist' => false]);
        $this->trip->update(['status' => Trip::STATUS_SCHEDULED, 'started_at' => null]);
        app(TripService::class)->startTrip($this->trip);
        $this->trip->tripStops()->update(['arrived_at' => now()]);
    }

    private function mark(Student $student, string $status): void
    {
        app(HandoverService::class)->markAttendance($this->trip, $student, $this->attendant, $status);
    }

    private function plannedAbsence(Student $student): void
    {
        AbsenceRequest::create([
            'student_id' => $student->id,
            'guardian_id' => $this->arifGuardian->id,
            'start_date' => today(),
            'end_date' => today(),
            'status' => AbsenceRequest::STATUS_ACTIVE,
        ]);
    }

    private function endTrip()
    {
        return $this->actingAs($this->dispatcher)->post(route('trips.complete', $this->trip));
    }

    /** F14: a morning drop-off is a school drop-off; in the afternoon an approved person collects. */
    private function handOver(BoardingEvent $event): void
    {
        $how = $this->trip->shift === Trip::SHIFT_MORNING
            ? ['school_drop' => 1]
            : ['authorized_pickup_id' => AuthorizedPickup::firstOrCreate(
                ['guardian_id' => $this->arifGuardian->id, 'student_id' => $event->student_id],
                ['name' => 'Rina Rahman', 'relation' => 'aunt', 'phone' => '01700000000', 'approval_status' => AuthorizedPickup::STATUS_APPROVED],
            )->id];

        $this->actingAs($this->attendant)
            ->post(route('handover.verify', $event), $how + ['handover_note' => 'Received at the gate'])
            ->assertSessionHas('status');
    }

    private function board(Student $student, bool $dropped = false): BoardingEvent
    {
        return $this->event($student, [
            'boarding_status' => BoardingEvent::BOARDING_BOARDED,
            'boarded_at' => now(),
        ] + ($dropped ? ['handover_status' => BoardingEvent::HANDOVER_VERIFIED, 'dropped_off_at' => now()] : []));
    }

    private function event(Student $student, array $attributes): BoardingEvent
    {
        return BoardingEvent::create($attributes + [
            'trip_id' => $this->trip->id,
            'student_id' => $student->id,
            'stop_id' => $this->stop->id,
            'boarding_status' => BoardingEvent::BOARDING_PENDING,
            'handover_status' => BoardingEvent::HANDOVER_PENDING,
        ]);
    }

    private function mismatchAlerts()
    {
        return Alert::where('trip_id', $this->trip->id)->where('type', 'headcount_mismatch');
    }

    private function makeStudent(string $name): Student
    {
        return Student::create([
            'provider_id' => $this->provider->id,
            'route_id' => $this->route->id,
            'stop_id' => $this->stop->id,
            'name' => $name,
            'grade' => '5',
            'status' => Student::STATUS_ACTIVE,
        ]);
    }

    private function makeUser(string $role, string $name): User
    {
        static $n = 0;
        $n++;

        return User::create([
            'provider_id' => $this->provider->id,
            'name' => $name,
            'email' => "user{$n}@test.example",
            'phone' => '017'.random_int(10000000, 99999999),
            'password' => 'password',
            'role' => $role,
            'is_active' => true,
        ]);
    }
}
