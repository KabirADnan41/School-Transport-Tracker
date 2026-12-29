<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Incident;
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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TripSchedulingTest extends TestCase
{
    use RefreshDatabase;

    private Provider $provider;

    private TripService $trips;

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 16 Nov 2026, 5:00 AM (an operating day, before the morning run).
        Carbon::setTestNow(Carbon::parse('2026-11-16 05:00:00'));
        CarbonImmutable::setTestNow(Carbon::now());

        // These tests cover scheduling and delays; the checklist gate has its own tests (PreTripChecklistTest).
        config(['transport.require_checklist' => false]);

        $this->seed();
        $this->provider = Provider::firstOrFail();
        $this->trips = app(TripService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_generates_a_trip_per_assignment_with_the_route_timetable(): void
    {
        $result = $this->trips->generateDailyTrips($this->provider->id, today());

        $this->assertCount(4, $result['created']);

        $morning = $this->trip('Dhanmondi Line', 'morning');
        $this->assertSame(Trip::STATUS_SCHEDULED, $morning->status);
        $this->assertSame(
            ['Dhanmondi 27', 'Lalmatia Block D', 'Mohammadpur Town Hall', 'Shyamoli Square', 'Sunrise School Campus'],
            $morning->tripStops->map->stop->pluck('name')->all(),
        );
        $this->assertSame('07:00:00', $morning->tripStops->first()->scheduled_time);

        // Afternoon trips leave school first and drop children off in reverse order.
        $afternoon = $this->trip('Dhanmondi Line', 'afternoon');
        $this->assertSame('Sunrise School Campus', $afternoon->tripStops->first()->stop->name);
        $this->assertSame('13:30:00', $afternoon->tripStops->first()->scheduled_time);
    }

    public function test_generation_is_idempotent(): void
    {
        $this->trips->generateDailyTrips($this->provider->id, today());
        $second = $this->trips->generateDailyTrips($this->provider->id, today());

        $this->assertCount(0, $second['created']);
        $this->assertSame(4, Trip::count());
    }

    public function test_skips_a_vehicle_with_an_expired_fitness_certificate_and_alerts_dispatch(): void
    {
        $result = $this->trips->generateDailyTrips($this->provider->id, today());

        $this->assertFalse(Trip::where('route_id', $this->route('Uttara Express')->id)->exists());
        $this->assertStringContainsString('not fit to run', implode(' ', $result['skipped']));

        $alert = Alert::where('type', Alert::TYPE_VEHICLE_UNFIT)->sole();
        $this->assertSame(Alert::SEVERITY_CRITICAL, $alert->severity);
        $this->assertTrue(Notification::where('user_id', $this->user('dispatcher@example.com')->id)->where('type', 'vehicle_unfit')->exists());

        // Running again does not duplicate the alert.
        $this->trips->generateDailyTrips($this->provider->id, today());
        $this->assertSame(1, Alert::where('type', Alert::TYPE_VEHICLE_UNFIT)->count());
    }

    public function test_no_trips_on_a_non_operating_day(): void
    {
        $friday = CarbonImmutable::parse('2026-11-20');

        $result = $this->trips->generateDailyTrips($this->provider->id, $friday);

        $this->assertCount(0, $result['created']);
        $this->assertSame(0, Trip::count());
    }

    public function test_on_time_arrival_raises_no_alert(): void
    {
        $trip = $this->startedMorningTrip('06:58');

        $alert = $this->trips->recordStopArrival($trip->tripStops[0], $this->at('07:03'), $this->at('07:03'));

        $this->assertNull($alert);
        $this->assertSame(3, $trip->tripStops[0]->fresh()->delay_minutes);
        $this->assertSame(0, Alert::where('type', Alert::TYPE_DELAY)->count());
    }

    /** SRS F10: more than 15 minutes late. Dhanmondi 27 is due at 07:00. */
    #[DataProvider('delayBoundaries')]
    public function test_arrival_alerts_only_when_more_than_15_minutes_late(string $time, bool $alerted): void
    {
        $trip = $this->startedMorningTrip('07:00');

        $alert = $this->trips->recordStopArrival($trip->tripStops[0], $this->at($time), $this->at($time));

        $this->assertSame($alerted, $alert !== null);
        $this->assertSame($alerted ? 1 : 0, Alert::where('trip_stop_id', $trip->tripStops[0]->id)->count());
    }

    #[DataProvider('delayBoundaries')]
    public function test_overdue_check_alerts_only_when_more_than_15_minutes_late(string $time, bool $alerted): void
    {
        $trip = $this->startedMorningTrip('07:00');

        $this->trips->detectOverdueStops($this->at($time));

        $this->assertSame($alerted, Alert::where('trip_stop_id', $trip->tripStops[0]->id)->exists());
    }

    public static function delayBoundaries(): array
    {
        return ['14 min' => ['07:14', false], 'exactly 15 min' => ['07:15', false], '16 min' => ['07:16', true]];
    }

    public function test_repeated_checks_and_the_arrival_keep_one_alert_and_one_notification(): void
    {
        $trip = $this->startedMorningTrip('07:00');

        $this->trips->detectOverdueStops($this->at('07:16'));
        $this->trips->detectOverdueStops($this->at('07:17'));
        $this->trips->recordStopArrival($trip->tripStops[0], $this->at('07:18'), $this->at('07:18'));

        $this->assertSame(1, Alert::where('trip_stop_id', $trip->tripStops[0]->id)->count());
        $this->assertSame(1, Notification::where('user_id', $this->user('guardian@example.com')->id)
            ->where('type', 'bus_delay')->where('body', 'like', '%Dhanmondi Line%')->count());
    }

    public function test_late_arrival_raises_an_alert_with_late_start_as_the_cause(): void
    {
        $trip = $this->startedMorningTrip('07:20');

        $alert = $this->trips->recordStopArrival($trip->tripStops[0], $this->at('07:24'), $this->at('07:24'));

        $this->assertNotNull($alert);
        $this->assertSame(24, $alert->delay_minutes);
        $this->assertSame(Alert::SEVERITY_MAJOR, $alert->severity);
        $this->assertSame('late_start', $alert->causes[0]['code']);
        $this->assertSame('high', $alert->causes[0]['confidence']);
    }

    public function test_delay_alert_notifies_dispatch_and_guardians_of_upcoming_stops_only(): void
    {
        $trip = $this->startedMorningTrip('07:00');
        $this->trips->recordStopArrival($trip->tripStops[0], $this->at('07:01'), $this->at('07:01'));

        // Lalmatia (stop 2) is reached 16 min late. Tanvir's children board right here, so they are not told the bus
        // is late (it has arrived); Farhana's daughter boards later at Shyamoli, so she is.
        $this->trips->recordStopArrival($trip->tripStops[1], $this->at('07:26'), $this->at('07:26'));

        $this->assertTrue(Notification::where('user_id', $this->user('dispatcher@example.com')->id)->where('type', 'delay_alert')->exists());
        $this->assertFalse(Notification::where('user_id', $this->user('guardian@example.com')->id)->where('type', 'bus_delay')->exists());
        $this->assertTrue(Notification::where('user_id', $this->user('guardian2@example.com')->id)->where('type', 'bus_delay')->exists());

        // Shyamoli (stop 4) is 20 min overdue and the bus has not reached it: Tanvir's children are already on board,
        // so only Farhana, who is waiting there, is told.
        Notification::query()->delete();
        $this->trips->recordStopArrival($trip->tripStops[2], $this->at('07:31'), $this->at('07:31'));
        $this->trips->detectOverdueStops($this->at('07:50'));

        $this->assertFalse(Notification::where('user_id', $this->user('guardian@example.com')->id)->where('type', 'bus_delay')->exists());
        $this->assertTrue(Notification::where('user_id', $this->user('guardian2@example.com')->id)->where('type', 'bus_delay')->exists());
    }

    public function test_delay_carried_over_from_an_earlier_stop_is_identified(): void
    {
        $trip = $this->startedMorningTrip('07:00');
        $this->trips->recordStopArrival($trip->tripStops[0], $this->at('07:15'), $this->at('07:15'));

        $alert = $this->trips->recordStopArrival($trip->tripStops[1], $this->at('07:26'), $this->at('07:26'));

        $this->assertSame('carried_over', $alert->causes[0]['code']);
    }

    public function test_heavy_traffic_and_a_stationary_bus_are_detected_from_gps(): void
    {
        $trip = $this->startedMorningTrip('07:00');
        $this->trips->recordStopArrival($trip->tripStops[0], $this->at('07:00'), $this->at('07:00'));

        foreach (['07:02' => 4, '07:06' => 1, '07:10' => 0, '07:14' => 1, '07:18' => 5, '07:22' => 3] as $time => $speed) {
            LocationPing::create([
                'trip_id' => $trip->id, 'driver_id' => $trip->driver_id,
                'latitude' => 23.757, 'longitude' => 90.372, 'speed_kmh' => $speed, 'recorded_at' => $this->at($time),
            ]);
        }

        $alert = $this->trips->recordStopArrival($trip->tripStops[1], $this->at('07:26'), $this->at('07:26'));
        $codes = array_column($alert->causes, 'code');

        $this->assertContains('slow_traffic', $codes);
        $this->assertContains('stationary', $codes);
        $this->assertContains('segment_loss', $codes);
    }

    public function test_open_incident_is_reported_as_a_cause(): void
    {
        $trip = $this->startedMorningTrip('07:00');
        Incident::create([
            'provider_id' => $this->provider->id, 'trip_id' => $trip->id, 'reported_by' => $trip->driver_id,
            'category' => 'breakdown', 'description' => 'Flat tyre near Dhanmondi 27', 'status' => Incident::STATUS_OPEN,
        ]);

        $alert = $this->trips->recordStopArrival($trip->tripStops[0], $this->at('07:30'), $this->at('07:30'));

        $this->assertContains('incident', array_column($alert->causes, 'code'));
    }

    public function test_recurring_delays_at_a_stop_are_identified(): void
    {
        $route = $this->route('Dhanmondi Line');

        // Three earlier mornings were late at Lalmatia.
        foreach (['2026-11-09', '2026-11-10', '2026-11-11'] as $day) {
            $this->trips->generateDailyTrips($this->provider->id, CarbonImmutable::parse($day));
            $past = Trip::where('route_id', $route->id)->where('shift', 'morning')->whereDate('trip_date', $day)->firstOrFail();
            $past->tripStops()->where('stop_order', 2)->update(['arrived_at' => "{$day} 07:26:00", 'delay_minutes' => 16]);
        }

        $trip = $this->startedMorningTrip('07:00');
        $this->trips->recordStopArrival($trip->tripStops[0], $this->at('07:00'), $this->at('07:00'));
        $alert = $this->trips->recordStopArrival($trip->tripStops[1], $this->at('07:26'), $this->at('07:26'));

        $this->assertContains('recurring', array_column($alert->causes, 'code'));
    }

    public function test_overdue_check_flags_a_trip_that_has_not_started_without_spamming(): void
    {
        $this->trips->generateDailyTrips($this->provider->id, today());

        $this->travelTo($this->at('07:16'));
        $this->assertSame(2, $this->trips->detectOverdueStops()); // both morning trips

        $alert = Alert::where('type', Alert::TYPE_LATE_START)->whereHas('trip.route', fn ($q) => $q->where('name', 'Dhanmondi Line'))->sole();
        $this->assertSame(16, $alert->delay_minutes);
        $this->assertSame('not_started', $alert->causes[0]['code']);

        // A minute later: the alert is updated, but nobody is notified again.
        $this->travelTo($this->at('07:17'));
        $this->assertSame(0, $this->trips->detectOverdueStops());
        $this->assertSame(17, $alert->fresh()->delay_minutes);

        // Crossing the "major" threshold escalates and notifies again.
        $this->travelTo($this->at('07:21'));
        $this->assertSame(2, $this->trips->detectOverdueStops());
        $this->assertSame(Alert::SEVERITY_MAJOR, $alert->fresh()->severity);
    }

    public function test_overdue_check_flags_a_running_bus_that_has_not_reached_its_next_stop(): void
    {
        $trip = $this->startedMorningTrip('07:00');
        $this->trips->recordStopArrival($trip->tripStops[0], $this->at('07:00'), $this->at('07:00'));

        // Lalmatia is due at 07:10, so at 07:25 the bus is exactly 15 min behind: no alert yet.
        $this->trips->detectOverdueStops($this->at('07:25'));
        $this->assertFalse(Alert::where('trip_stop_id', $trip->tripStops[1]->id)->exists());

        $this->trips->detectOverdueStops($this->at('07:26'));

        $alert = Alert::where('trip_stop_id', $trip->tripStops[1]->id)->sole();
        $this->assertSame(Alert::TYPE_DELAY, $alert->type);
        $this->assertStringContainsString('has not reached Lalmatia Block D', $alert->message);
        // Marking the first stop put the bus on the map there, and nothing has been heard since.
        $this->assertContains('gps_gap', array_column($alert->causes, 'code'));
    }

    public function test_dispatcher_can_generate_trips_and_review_alerts_in_the_browser(): void
    {
        $dispatcher = $this->user('dispatcher@example.com');

        $this->actingAs($dispatcher)
            ->post(route('trips.generate'), ['date' => '2026-11-16'])
            ->assertRedirect(route('trips.index', ['date' => '2026-11-16']))
            ->assertSessionHas('status', '4 trip(s) scheduled for Monday, 16 Nov 2026.');

        $this->actingAs($dispatcher)->get(route('trips.index', ['date' => '2026-11-16']))
            ->assertOk()->assertSee('Dhanmondi Line')->assertSee('Gulshan Line');

        $trip = $this->trip('Dhanmondi Line', 'morning');
        $this->actingAs($dispatcher)->get(route('trips.show', $trip))->assertOk()->assertSee('Lalmatia Block D')->assertSee('Arif Ahmed');

        $this->actingAs($dispatcher)->get(route('alerts.index'))->assertOk()->assertSee('Vehicle not roadworthy');
    }

    public function test_driver_marks_arrival_on_own_trip_only(): void
    {
        $trip = $this->startedMorningTrip('07:00');
        $tripStop = $trip->tripStops[0];
        Carbon::setTestNow(Carbon::parse('2026-11-16 07:30:00')); // the bus reaches the stop at 07:30

        $this->actingAs($this->user('driver2@example.com'))
            ->post(route('trip-stops.arrive', $tripStop))
            ->assertForbidden();

        $this->actingAs($this->user('driver@example.com'))
            ->post(route('trip-stops.arrive', $tripStop))
            ->assertSessionHas('status', fn ($message) => str_contains($message, '30 min late'));

        $this->assertSame(30, $tripStop->fresh()->delay_minutes);
    }

    public function test_guardians_cannot_generate_trips_or_see_alerts(): void
    {
        $guardian = $this->user('guardian@example.com');

        $this->actingAs($guardian)->post(route('trips.generate'), ['date' => '2026-11-16'])->assertForbidden();
        $this->actingAs($guardian)->get(route('alerts.index'))->assertForbidden();
    }

    private function startedMorningTrip(string $startedAt): Trip
    {
        $this->trips->generateDailyTrips($this->provider->id, today());
        $trip = $this->trip('Dhanmondi Line', 'morning');
        $this->trips->startTrip($trip, $this->at($startedAt));

        return $trip->fresh(['tripStops.stop', 'tripStops.trip']);
    }

    private function trip(string $routeName, string $shift): Trip
    {
        return Trip::query()
            ->where('route_id', $this->route($routeName)->id)
            ->where('shift', $shift)
            ->whereDate('trip_date', today()->toDateString())
            ->with('tripStops.stop')
            ->firstOrFail();
    }

    private function route(string $name): Route
    {
        return Route::where('name', $name)->firstOrFail();
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-11-16 '.$time);
    }
}
