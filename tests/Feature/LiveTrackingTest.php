<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\LocationPing;
use App\Models\Notification;
use App\Models\Provider;
use App\Models\Route;
use App\Models\Trip;
use App\Models\TripStop;
use App\Models\User;
use App\Services\TripService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * F8 live location tracking and F9 stop arrival & progress updates.
 *
 * Dhanmondi Line morning: Dhanmondi 27 07:00, Lalmatia Block D 07:10 (Arif,
 * Sara), Mohammadpur Town Hall 07:20, Shyamoli Square 07:30 (Rumana), School 07:50.
 */
class LiveTrackingTest extends TestCase
{
    use RefreshDatabase;

    private TripService $trips;

    private Trip $dhanmondi;

    protected function setUp(): void
    {
        parent::setUp();

        // These tests cover live tracking; the checklist gate has its own tests (PreTripChecklistTest).
        config(['transport.require_checklist' => false]);

        $this->at('2026-11-16 05:00:00');
        $this->seed();
        $this->trips = app(TripService::class);
        $this->trips->generateDailyTrips(Provider::firstOrFail()->id, today());
        $this->dhanmondi = $this->trip('Dhanmondi Line');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    // F8: location sharing

    public function test_the_driver_shares_location_and_speed_is_derived_between_fixes(): void
    {
        $driver = $this->user('driver@example.com');
        $this->at('2026-11-16 06:58:00');
        $this->trips->startTrip($this->dhanmondi);

        $this->actingAs($driver)
            ->postJson(route('trips.location.store', $this->dhanmondi), ['latitude' => 23.7561, 'longitude' => 90.3755])
            ->assertCreated()
            ->assertJson(['next_in_seconds' => 10, 'speed_kmh' => null]);

        // 10 seconds later, about 111 m further north: roughly 40 km/h.
        $this->at('2026-11-16 06:58:10');
        $response = $this->actingAs($driver)
            ->postJson(route('trips.location.store', $this->dhanmondi), ['latitude' => 23.7571, 'longitude' => 90.3755])
            ->assertCreated();

        $this->assertEqualsWithDelta(40, $response->json('speed_kmh'), 1);
        $this->assertSame(2, LocationPing::where('trip_id', $this->dhanmondi->id)->where('driver_id', $driver->id)->count());
    }

    public function test_a_speed_reported_by_the_phone_is_kept(): void
    {
        $this->trips->startTrip($this->dhanmondi);

        $this->actingAs($this->user('driver@example.com'))
            ->postJson(route('trips.location.store', $this->dhanmondi), ['latitude' => 23.75, 'longitude' => 90.37, 'speed_kmh' => 18.5])
            ->assertCreated();

        $this->assertSame(18.5, LocationPing::firstOrFail()->speed_kmh);
    }

    public function test_only_the_trips_own_driver_can_send_its_location(): void
    {
        $this->trips->startTrip($this->dhanmondi);
        $fix = ['latitude' => 23.75, 'longitude' => 90.37];

        foreach (['driver2@example.com', 'attendant@example.com', 'dispatcher@example.com', 'guardian@example.com'] as $email) {
            $this->actingAs($this->user($email))->postJson(route('trips.location.store', $this->dhanmondi), $fix)->assertForbidden();
        }

        $this->assertSame(0, LocationPing::count());
    }

    public function test_location_is_refused_before_the_trip_starts_and_when_invalid(): void
    {
        $driver = $this->user('driver@example.com');

        $this->actingAs($driver)
            ->postJson(route('trips.location.store', $this->dhanmondi), ['latitude' => 23.75, 'longitude' => 90.37])
            ->assertStatus(422);

        $this->trips->startTrip($this->dhanmondi);

        $this->actingAs($driver)
            ->postJson(route('trips.location.store', $this->dhanmondi), ['latitude' => 123, 'longitude' => 90.37])
            ->assertJsonValidationErrors('latitude');

        $this->assertSame(0, LocationPing::count());
    }

    public function test_the_live_feed_shows_the_latest_position_and_marks_old_fixes_as_not_live(): void
    {
        $this->at('2026-11-16 06:58:00');
        $this->trips->startTrip($this->dhanmondi);
        $this->actingAs($this->user('driver@example.com'))
            ->postJson(route('trips.location.store', $this->dhanmondi), ['latitude' => 23.7561, 'longitude' => 90.3755]);

        $dispatcher = $this->user('dispatcher@example.com');

        $this->at('2026-11-16 06:58:20');
        $this->actingAs($dispatcher)->getJson(route('trips.live', $this->dhanmondi))
            ->assertOk()
            ->assertJsonPath('location.lat', 23.7561)
            ->assertJsonPath('location.live', true)
            ->assertJsonPath('refresh_seconds', 10)
            ->assertJsonCount(1, 'trail')
            ->assertJsonCount(5, 'stops');

        // Two minutes without an update: still shown, but as "last seen".
        $this->at('2026-11-16 07:00:30');
        $this->actingAs($dispatcher)->getJson(route('trips.live', $this->dhanmondi))
            ->assertJsonPath('location.live', false);
    }

    public function test_guardians_can_follow_only_their_childrens_buses(): void
    {
        $tanvir = $this->user('guardian@example.com');

        $this->actingAs($tanvir)->getJson(route('trips.live', $this->dhanmondi))->assertOk()
            ->assertJsonPath('children.0.name', 'Arif Ahmed')
            ->assertJsonPath('children.1.name', 'Sara Ahmed')
            ->assertJsonMissing(['name' => 'Rumana Islam']);

        $this->actingAs($tanvir)->getJson(route('trips.live', $this->trip('Gulshan Line')))->assertNotFound();
    }

    // F9: arrivals and progress

    public function test_guardians_see_current_stop_stops_away_and_expected_time_with_the_delay(): void
    {
        $this->at('2026-11-16 07:00:00');
        $this->trips->startTrip($this->dhanmondi);

        // The driver taps "Arrived" at the first stop 5 minutes late.
        $this->at('2026-11-16 07:05:00');
        $this->actingAs($this->user('driver@example.com'))
            ->from(route('trips.drive', $this->dhanmondi))
            ->post(route('trip-stops.arrive', $this->stop('Dhanmondi 27')))
            ->assertRedirect(route('trips.drive', $this->dhanmondi));

        $this->at('2026-11-16 07:06:00');

        $this->actingAs($this->user('guardian@example.com'))->getJson(route('trips.live', $this->dhanmondi))
            ->assertJsonPath('delay_minutes', 5)
            ->assertJsonPath('current_stop.name', 'Dhanmondi 27')
            ->assertJsonPath('next_stop.name', 'Lalmatia Block D')
            ->assertJsonPath('next_stop.expected', '7:15 AM')
            ->assertJsonPath('children.0.stop', 'Lalmatia Block D')
            ->assertJsonPath('children.0.stops_away', 1)
            ->assertJsonPath('children.0.expected', '7:15 AM');

        $this->actingAs($this->user('guardian2@example.com'))->getJson(route('trips.live', $this->dhanmondi))
            ->assertJsonPath('children.0.name', 'Rumana Islam')
            ->assertJsonPath('children.0.stops_away', 3)
            ->assertJsonPath('children.0.expected', '7:35 AM');
    }

    public function test_expected_times_grow_while_the_bus_is_late_for_its_next_stop(): void
    {
        $this->at('2026-11-16 07:00:00');
        $this->trips->startTrip($this->dhanmondi);
        $this->trips->recordStopArrival($this->stop('Dhanmondi 27'), CarbonImmutable::parse('2026-11-16 07:01:00'), CarbonImmutable::parse('2026-11-16 07:01:00'));

        // Lalmatia was due at 07:10 and the bus is still not there at 07:18.
        $this->at('2026-11-16 07:18:00');

        $this->actingAs($this->user('guardian2@example.com'))->getJson(route('trips.live', $this->dhanmondi))
            ->assertJsonPath('delay_minutes', 8)
            ->assertJsonPath('children.0.expected', '7:38 AM');
    }

    public function test_a_reached_stop_shows_its_actual_time_and_zero_stops_away(): void
    {
        $this->at('2026-11-16 07:00:00');
        $this->trips->startTrip($this->dhanmondi);
        $this->trips->recordStopArrival($this->stop('Dhanmondi 27'), CarbonImmutable::parse('2026-11-16 07:00:00'), CarbonImmutable::parse('2026-11-16 07:00:00'));
        $this->trips->recordStopArrival($this->stop('Lalmatia Block D'), CarbonImmutable::parse('2026-11-16 07:12:00'), CarbonImmutable::parse('2026-11-16 07:12:00'));

        $this->actingAs($this->user('guardian@example.com'))->getJson(route('trips.live', $this->dhanmondi))
            ->assertJsonPath('children.0.reached', true)
            ->assertJsonPath('children.0.stops_away', 0)
            ->assertJsonPath('children.0.expected', '7:12 AM')
            ->assertJsonPath('stops_reached', 2);
    }

    public function test_every_new_arrival_regenerates_the_expected_times_of_the_stops_after_it(): void
    {
        $this->at('2026-11-16 07:00:00');
        $this->trips->startTrip($this->dhanmondi);
        $guardian = $this->user('guardian2@example.com'); // Rumana, Shyamoli Square (07:30)

        $this->trips->recordStopArrival($this->stop('Dhanmondi 27'), CarbonImmutable::parse('2026-11-16 07:04:00'), CarbonImmutable::parse('2026-11-16 07:04:00'));
        $this->at('2026-11-16 07:05:00');
        $this->actingAs($guardian)->getJson(route('trips.live', $this->dhanmondi))
            ->assertJsonPath('stops.1.expected', '7:14 AM')
            ->assertJsonPath('children.0.expected', '7:34 AM');

        // The next arrival is 12 minutes late: everything after it moves again.
        $this->trips->recordStopArrival($this->stop('Lalmatia Block D'), CarbonImmutable::parse('2026-11-16 07:22:00'), CarbonImmutable::parse('2026-11-16 07:22:00'));
        $this->at('2026-11-16 07:23:00');
        $this->actingAs($guardian)->getJson(route('trips.live', $this->dhanmondi))
            ->assertJsonPath('delay_minutes', 12)
            ->assertJsonPath('stops.2.expected', '7:32 AM')
            ->assertJsonPath('children.0.expected', '7:42 AM')
            ->assertJsonPath('stops.4.expected', '8:02 AM');
    }

    public function test_an_early_arrival_brings_the_next_stops_forward_but_never_into_the_past(): void
    {
        $this->at('2026-11-16 06:55:00');
        $this->trips->startTrip($this->dhanmondi);
        $this->trips->recordStopArrival($this->stop('Dhanmondi 27'), CarbonImmutable::parse('2026-11-16 06:56:00'), CarbonImmutable::parse('2026-11-16 06:56:00'));

        $this->at('2026-11-16 06:57:00');
        $this->actingAs($this->user('guardian@example.com'))->getJson(route('trips.live', $this->dhanmondi))
            ->assertJsonPath('delay_minutes', -4)
            ->assertJsonPath('children.0.expected', '7:06 AM');

        // At 07:08 the bus has not reached Lalmatia (expected 07:06): it is due now, not in the past.
        $this->at('2026-11-16 07:08:00');
        $this->actingAs($this->user('guardian@example.com'))->getJson(route('trips.live', $this->dhanmondi))
            ->assertJsonPath('children.0.expected', '7:08 AM');
    }

    public function test_correcting_an_arrival_time_regenerates_the_expected_times(): void
    {
        $this->at('2026-11-16 07:00:00');
        $this->trips->startTrip($this->dhanmondi);
        $this->trips->recordStopArrival($this->stop('Dhanmondi 27'), CarbonImmutable::parse('2026-11-16 07:02:00'), CarbonImmutable::parse('2026-11-16 07:02:00'));

        // "Arrived" was tapped at 07:02 but the bus really arrived at 07:16: dispatch corrects it.
        $this->at('2026-11-16 07:17:00');
        $this->actingAs($this->user('dispatcher@example.com'))
            ->from(route('trips.show', $this->dhanmondi))
            ->patch(route('trip-stops.arrival.update', $this->stop('Dhanmondi 27')), ['arrived_time' => '07:16'])
            ->assertRedirect(route('trips.show', $this->dhanmondi))
            ->assertSessionHas('status', fn ($m) => str_contains($m, '7:16 AM (16 min late)'));

        $this->assertSame(16, $this->stop('Dhanmondi 27')->delay_minutes);
        $this->assertTrue($this->dhanmondi->alerts()->where('type', 'delay')->exists()); // 16 min crosses the alert threshold

        $this->actingAs($this->user('guardian@example.com'))->getJson(route('trips.live', $this->dhanmondi))
            ->assertJsonPath('current_stop.arrived', '7:16 AM')
            ->assertJsonPath('children.0.expected', '7:26 AM');

        // Corrected back to earlier: the expected times follow.
        $this->actingAs($this->user('dispatcher@example.com'))
            ->patch(route('trip-stops.arrival.update', $this->stop('Dhanmondi 27')), ['arrived_time' => '07:09']);
        $this->actingAs($this->user('guardian@example.com'))->getJson(route('trips.live', $this->dhanmondi))
            ->assertJsonPath('children.0.expected', '7:19 AM');
    }

    public function test_impossible_arrival_corrections_are_refused(): void
    {
        $this->at('2026-11-16 07:00:00');
        $this->trips->startTrip($this->dhanmondi);
        $this->trips->recordStopArrival($this->stop('Dhanmondi 27'), CarbonImmutable::parse('2026-11-16 07:03:00'), CarbonImmutable::parse('2026-11-16 07:03:00'));
        $this->trips->recordStopArrival($this->stop('Lalmatia Block D'), CarbonImmutable::parse('2026-11-16 07:12:00'), CarbonImmutable::parse('2026-11-16 07:12:00'));
        $this->at('2026-11-16 07:15:00');
        $driver = $this->user('dispatcher@example.com');

        $cases = [
            ['Lalmatia Block D', '07:01', 'previous stop at 7:03 AM'], // before the previous stop
            ['Dhanmondi 27', '07:13', 'next stop at 7:12 AM'],        // after the next stop
            ['Lalmatia Block D', '07:20', 'in the future'],
            ['Mohammadpur Town Hall', '07:14', 'not been reached'],
        ];

        foreach ($cases as [$stop, $time, $reason]) {
            $this->actingAs($driver)
                ->patch(route('trip-stops.arrival.update', $this->stop($stop)), ['arrived_time' => $time])
                ->assertSessionHasErrors('arrived_time');

            $this->assertStringContainsString($reason, session('errors')->first('arrived_time'));
        }

        $this->assertSame('07:12', $this->stop('Lalmatia Block D')->arrived_at->format('H:i'));

        $this->actingAs($this->user('guardian@example.com'))
            ->patch(route('trip-stops.arrival.update', $this->stop('Lalmatia Block D')), ['arrived_time' => '07:10'])
            ->assertForbidden();
    }

    // Pages

    public function test_a_driver_who_starts_the_trip_is_taken_to_driver_mode(): void
    {
        $this->actingAs($this->user('driver@example.com'))
            ->from(route('trips.show', $this->dhanmondi))
            ->post(route('trips.start', $this->dhanmondi))
            ->assertRedirect(route('trips.drive', $this->dhanmondi));

        // Dispatch starting it on the driver's behalf stays on the page they were on.
        $gulshan = $this->trip('Gulshan Line');
        $this->actingAs($this->user('dispatcher@example.com'))
            ->from(route('trips.show', $gulshan))
            ->post(route('trips.start', $gulshan))
            ->assertRedirect(route('trips.show', $gulshan));

        $this->actingAs($this->user('driver@example.com'))->get(route('trips.show', $this->dhanmondi))
            ->assertSee('open driver mode');
    }

    public function test_driver_mode_asks_for_location_access_before_the_trip_starts(): void
    {
        $this->actingAs($this->user('driver@example.com'))->get(route('trips.drive', $this->dhanmondi))
            ->assertOk()
            ->assertSee('Allow location access')
            ->assertSee('id="driver-map"', false)
            ->assertSee('Start trip')
            ->assertDontSee('id="simulate"', false); // simulation is only offered once the trip runs
    }

    public function test_driver_mode_is_only_for_the_trips_driver(): void
    {
        $this->trips->startTrip($this->dhanmondi);

        $this->actingAs($this->user('driver@example.com'))->get(route('trips.drive', $this->dhanmondi))
            ->assertOk()->assertSee('Arrived at Dhanmondi 27')->assertSee('Simulate GPS');

        $this->actingAs($this->user('driver2@example.com'))->get(route('trips.drive', $this->dhanmondi))->assertForbidden();
        $this->actingAs($this->user('dispatcher@example.com'))->get(route('trips.drive', $this->dhanmondi))->assertForbidden();
    }

    public function test_tracking_pages_render_for_guardians_and_dispatchers(): void
    {
        $this->actingAs($this->user('guardian@example.com'))->get(route('track.index'))
            ->assertOk()->assertSee('Dhanmondi Line')->assertDontSee('Gulshan Line')
            ->assertSee(route('trips.live', $this->dhanmondi), false);

        $this->actingAs($this->user('dispatcher@example.com'))->get(route('track.index'))->assertForbidden();

        $this->actingAs($this->user('dispatcher@example.com'))->get(route('trips.show', $this->dhanmondi))
            ->assertOk()->assertSee('Live location')->assertSee('data-live-trip', false);
    }

    // Arrival checks and delay alerts after a correction

    public function test_stops_have_to_be_reached_in_order(): void
    {
        $this->at('2026-11-16 06:58:00');
        $this->trips->startTrip($this->dhanmondi);
        $this->at('2026-11-16 07:30:00');
        $driver = $this->user('driver@example.com');

        $this->actingAs($driver)->post(route('trip-stops.arrive', $this->stop('Mohammadpur Town Hall')))
            ->assertSessionHasErrors(['trip' => 'Mark Dhanmondi 27 as reached first: stops are reached in order.']);
        $this->assertNull($this->stop('Mohammadpur Town Hall')->fresh()->arrived_at);

        $this->actingAs($driver)->post(route('trip-stops.arrive', $this->stop('Dhanmondi 27')))->assertSessionHasNoErrors();
        $this->actingAs($driver)->post(route('trip-stops.arrive', $this->stop('Mohammadpur Town Hall')))
            ->assertSessionHasErrors(['trip' => 'Mark Lalmatia Block D as reached first: stops are reached in order.']);
    }

    public function test_an_arrival_time_cannot_be_in_the_future_or_before_the_trip_or_the_previous_stop(): void
    {
        $this->at('2026-11-16 07:00:00');
        $this->trips->startTrip($this->dhanmondi);
        $driver = $this->user('dispatcher@example.com'); // only dispatch chooses times
        $arrive = fn (string $stop, string $time) => $this->actingAs($driver)->post(route('trip-stops.arrive', $this->stop($stop)), ['arrived_time' => $time]);

        $arrive('Dhanmondi 27', '07:30')->assertSessionHasErrors(['trip' => 'The arrival time cannot be in the future.']);
        $arrive('Dhanmondi 27', '03:00')->assertSessionHasErrors('trip');
        $this->assertNull($this->stop('Dhanmondi 27')->fresh()->arrived_at);

        $this->at('2026-11-16 07:10:00');
        $arrive('Dhanmondi 27', '07:05')->assertSessionHasNoErrors();
        $arrive('Lalmatia Block D', '07:01')->assertSessionHasErrors(['trip' => 'The bus reached the previous stop at 7:05 AM, so it cannot have arrived here earlier.']);
        $this->assertNull($this->stop('Lalmatia Block D')->fresh()->arrived_at);
    }

    public function test_correcting_an_arrival_to_on_time_resolves_its_delay_alert_and_a_smaller_delay_lowers_it(): void
    {
        $this->at('2026-11-16 07:00:00');
        $this->trips->startTrip($this->dhanmondi);
        $driver = $this->user('driver@example.com');
        $dispatcher = $this->user('dispatcher@example.com'); // only dispatch changes a recorded time
        $first = $this->stop('Dhanmondi 27'); // due 07:00

        $this->at('2026-11-16 07:40:00');
        $this->actingAs($driver)->post(route('trip-stops.arrive', $first));
        $alert = Alert::where('trip_stop_id', $first->id)->firstOrFail();
        $this->assertSame([Alert::SEVERITY_CRITICAL, Alert::STATUS_OPEN, 40], [$alert->severity, $alert->status, $alert->delay_minutes]);

        // It was really 07:20: still late, but less.
        $this->actingAs($dispatcher)->patch(route('trip-stops.arrival.update', $first), ['arrived_time' => '07:20']);
        $alert->refresh();
        $this->assertSame([Alert::severityFor(20), Alert::STATUS_OPEN, 20], [$alert->severity, $alert->status, $alert->delay_minutes]);

        // And in fact on time: nothing is late any more.
        $this->actingAs($dispatcher)->patch(route('trip-stops.arrival.update', $first), ['arrived_time' => '07:01']);
        $alert->refresh();
        $this->assertSame(Alert::STATUS_RESOLVED, $alert->status);
        $this->assertNotNull($alert->resolved_at);
    }

    public function test_an_alert_closed_by_a_correction_opens_again_when_the_stop_is_corrected_back_to_late(): void
    {
        $this->at('2026-11-16 06:58:00');
        $this->trips->startTrip($this->dhanmondi);
        $this->at('2026-11-16 07:00:00');
        $this->trips->recordStopArrival($this->stop('Dhanmondi 27'));
        $this->at('2026-11-16 07:30:00');
        $this->trips->recordStopArrival($this->stop('Lalmatia Block D'));

        $alert = Alert::where('trip_stop_id', $this->stop('Lalmatia Block D')->id)->firstOrFail();
        $this->assertSame(Alert::STATUS_OPEN, $alert->status);

        $this->at('2026-11-16 07:31:00');
        $this->trips->correctStopArrival($this->stop('Lalmatia Block D'), Carbon::parse('2026-11-16 07:12:00'));
        $this->assertSame(Alert::STATUS_RESOLVED, $alert->fresh()->status);

        // Told again: the bus really was late after all.
        Notification::query()->delete();
        $this->trips->correctStopArrival($this->stop('Lalmatia Block D'), Carbon::parse('2026-11-16 07:30:00'));

        $this->assertSame(Alert::STATUS_OPEN, $alert->fresh()->status);
        $this->assertNull($alert->fresh()->resolved_at);
        $this->assertSame(1, Alert::where('trip_stop_id', $this->stop('Lalmatia Block D')->id)->count());
        $this->assertTrue(Notification::where('type', 'delay_alert')->exists());

        // Saving the same late time again does not tell anyone a second time.
        Notification::query()->delete();
        $this->trips->correctStopArrival($this->stop('Lalmatia Block D'), Carbon::parse('2026-11-16 07:30:00'));
        $this->assertSame(0, Notification::where('type', 'delay_alert')->count());
    }

    public function test_an_alert_closed_by_a_person_stays_closed_when_the_stop_is_corrected(): void
    {
        $this->at('2026-11-16 06:58:00');
        $this->trips->startTrip($this->dhanmondi);
        $this->at('2026-11-16 07:00:00');
        $this->trips->recordStopArrival($this->stop('Dhanmondi 27'));
        $this->at('2026-11-16 07:30:00');
        $this->trips->recordStopArrival($this->stop('Lalmatia Block D'));

        Alert::where('trip_stop_id', $this->stop('Lalmatia Block D')->id)->firstOrFail()->resolve();

        $this->at('2026-11-16 07:31:00');
        $this->trips->correctStopArrival($this->stop('Lalmatia Block D'), Carbon::parse('2026-11-16 07:29:00'));

        $this->assertSame(Alert::STATUS_RESOLVED, Alert::where('trip_stop_id', $this->stop('Lalmatia Block D')->id)->firstOrFail()->status);
    }

    public function test_a_late_arrival_does_not_tell_the_guardians_of_the_stop_the_bus_just_reached(): void
    {
        $this->at('2026-11-16 06:58:00');
        $this->trips->startTrip($this->dhanmondi);
        $this->at('2026-11-16 07:00:00');
        $this->trips->recordStopArrival($this->stop('Dhanmondi 27'));
        $this->at('2026-11-16 07:30:00');
        $this->trips->recordStopArrival($this->stop('Lalmatia Block D'));

        // Lalmatia: Tanvir's children are being picked up now. Rumana (Shyamoli) still has the bus to wait for.
        $this->assertFalse(Notification::where('user_id', $this->user('guardian@example.com')->id)->where('type', 'bus_delay')->exists());
        $this->assertTrue(Notification::where('user_id', $this->user('guardian2@example.com')->id)->where('type', 'bus_delay')->exists());
    }

    public function test_a_deactivated_guardian_account_is_not_sent_delay_notices(): void
    {
        $this->user('guardian2@example.com')->update(['is_active' => false]);

        $this->at('2026-11-16 06:58:00');
        $this->trips->startTrip($this->dhanmondi);
        $this->at('2026-11-16 07:00:00');
        $this->trips->recordStopArrival($this->stop('Dhanmondi 27'));
        $this->at('2026-11-16 07:30:00');
        $this->trips->recordStopArrival($this->stop('Lalmatia Block D'));

        $this->assertSame(0, Notification::where('user_id', $this->user('guardian2@example.com')->id)->where('type', 'bus_delay')->count());
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time));
        CarbonImmutable::setTestNow(Carbon::now());
    }

    private function trip(string $route, string $shift = 'morning'): Trip
    {
        return Trip::where('route_id', Route::where('name', $route)->value('id'))
            ->where('shift', $shift)
            ->firstOrFail();
    }

    private function stop(string $name): TripStop
    {
        return $this->dhanmondi->tripStops()->whereHas('stop', fn ($q) => $q->where('name', $name))->firstOrFail();
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    public function test_old_gps_pings_are_pruned_and_recent_ones_kept(): void
    {
        $driver = $this->user('driver@example.com');
        $this->at('2026-11-16 07:00:00');

        $make = fn (string $when) => LocationPing::create([
            'trip_id' => $this->dhanmondi->id,
            'driver_id' => $driver->id,
            'latitude' => 23.75,
            'longitude' => 90.37,
            'recorded_at' => $when,
        ]);
        $make('2026-10-01 07:00:00'); // 46 days old
        $make('2026-10-18 07:00:00'); // 29 days old
        $make('2026-11-16 06:59:00');

        $this->artisan('tracking:prune-pings')->assertSuccessful();

        $this->assertSame(2, LocationPing::count());
        $this->assertSame(0, LocationPing::where('recorded_at', '<', '2026-10-17')->count());
    }

    // Pressing "Arrived" puts the bus on that stop

    public function test_pressing_arrived_puts_the_bus_on_that_stop_on_the_map(): void
    {
        $driver = $this->user('driver@example.com');
        $this->at('2026-11-16 06:58:00');
        $this->trips->startTrip($this->dhanmondi);

        // The last GPS fix is somewhere else, 200 m before the stop.
        $this->actingAs($driver)->postJson(route('trips.location.store', $this->dhanmondi), ['latitude' => 23.7580, 'longitude' => 90.3700]);

        $this->at('2026-11-16 07:00:00');
        $this->actingAs($driver)->post(route('trip-stops.arrive', $this->stop('Dhanmondi 27')))->assertSessionHasNoErrors();

        $stop = $this->dhanmondi->tripStops()->orderBy('stop_order')->first()->stop;
        $location = $this->actingAs($this->user('guardian@example.com'))->getJson(route('trips.live', $this->dhanmondi))
            ->assertOk()->json('location');

        $this->assertEqualsWithDelta((float) $stop->latitude, $location['lat'], 0.000001);
        $this->assertEqualsWithDelta((float) $stop->longitude, $location['lng'], 0.000001);
        $this->assertTrue($location['live']);
        $this->assertEquals(0, $location['speed_kmh']);
    }

    public function test_an_arrival_reported_minutes_late_does_not_move_the_bus_back(): void
    {
        $dispatcher = $this->user('dispatcher@example.com');
        $this->at('2026-11-16 06:58:00');
        $this->trips->startTrip($this->dhanmondi);
        $this->at('2026-11-16 07:10:00');

        // A phone call at 07:10 says the bus passed the first stop at 07:02.
        $this->actingAs($dispatcher)->post(route('trip-stops.arrive', $this->stop('Dhanmondi 27')), ['arrived_time' => '07:02'])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, LocationPing::count());
    }

    public function test_a_jump_between_two_fixes_is_not_shown_as_speed(): void
    {
        $driver = $this->user('driver@example.com');
        $this->at('2026-11-16 06:58:00');
        $this->trips->startTrip($this->dhanmondi);
        $this->actingAs($driver)->post(route('trip-stops.arrive', $this->stop('Dhanmondi 27')))->assertSessionHasNoErrors();

        // 10 s later a GPS fix 2 km away: 700 km/h would be nonsense.
        $this->at('2026-11-16 06:58:10');
        $this->actingAs($driver)->postJson(route('trips.location.store', $this->dhanmondi), ['latitude' => 23.7745, 'longitude' => 90.3655])
            ->assertCreated()->assertJson(['speed_kmh' => null]);
    }

    // Only dispatch sets or changes arrival times

    public function test_drivers_and_attendants_cannot_choose_or_change_an_arrival_time(): void
    {
        $this->at('2026-11-16 07:00:00');
        $this->trips->startTrip($this->dhanmondi);
        $first = $this->stop('Dhanmondi 27');
        $second = $this->stop('Lalmatia Block D');

        foreach (['driver@example.com', 'attendant@example.com'] as $email) {
            $this->actingAs($this->user($email))
                ->post(route('trip-stops.arrive', $first), ['arrived_time' => '06:59'])
                ->assertForbidden();
        }
        $this->assertNull($first->fresh()->arrived_at);

        // Pressing the button records the real time.
        $this->actingAs($this->user('driver@example.com'))->post(route('trip-stops.arrive', $first))->assertSessionHasNoErrors();
        $this->assertSame('07:00', $first->fresh()->arrived_at->format('H:i'));

        $this->at('2026-11-16 07:10:00');
        foreach (['driver@example.com', 'attendant@example.com'] as $email) {
            $this->actingAs($this->user($email))
                ->patch(route('trip-stops.arrival.update', $first), ['arrived_time' => '07:05'])
                ->assertForbidden();
        }
        $this->assertSame('07:00', $first->fresh()->arrived_at->format('H:i'));

        // Dispatch and the admin can.
        foreach (['dispatcher@example.com' => '07:03', 'admin@example.com' => '07:04'] as $email => $time) {
            $this->actingAs($this->user($email))
                ->patch(route('trip-stops.arrival.update', $first), ['arrived_time' => $time])
                ->assertSessionHasNoErrors();
            $this->assertSame($time, $first->fresh()->arrived_at->format('H:i'));
        }
        $this->actingAs($this->user('dispatcher@example.com'))
            ->post(route('trip-stops.arrive', $second), ['arrived_time' => '07:08'])->assertSessionHasNoErrors();
    }

    public function test_only_dispatch_sees_the_time_fields(): void
    {
        $this->at('2026-11-16 07:00:00');
        $this->trips->startTrip($this->dhanmondi);
        $this->trips->recordStopArrival($this->stop('Dhanmondi 27'), CarbonImmutable::parse('2026-11-16 07:00:00'), CarbonImmutable::parse('2026-11-16 07:00:00'));

        $this->actingAs($this->user('driver@example.com'))->get(route('trips.drive', $this->dhanmondi))
            ->assertOk()->assertDontSee('name="arrived_time"', false)->assertSee('Ask dispatch to change it');
        $this->actingAs($this->user('driver@example.com'))->get(route('trips.show', $this->dhanmondi))
            ->assertOk()->assertDontSee('name="arrived_time"', false);
        $this->actingAs($this->user('dispatcher@example.com'))->get(route('trips.show', $this->dhanmondi))
            ->assertOk()->assertSee('name="arrived_time"', false);
    }
}
