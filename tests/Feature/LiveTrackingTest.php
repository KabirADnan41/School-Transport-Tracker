<?php

namespace Tests\Feature;

use App\Models\LocationPing;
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
        $this->trips->recordStopArrival($this->stop('Dhanmondi 27'), CarbonImmutable::parse('2026-11-16 07:01:00'));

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
        $this->trips->recordStopArrival($this->stop('Dhanmondi 27'), CarbonImmutable::parse('2026-11-16 07:00:00'));
        $this->trips->recordStopArrival($this->stop('Lalmatia Block D'), CarbonImmutable::parse('2026-11-16 07:12:00'));

        $this->actingAs($this->user('guardian@example.com'))->getJson(route('trips.live', $this->dhanmondi))
            ->assertJsonPath('children.0.reached', true)
            ->assertJsonPath('children.0.stops_away', 0)
            ->assertJsonPath('children.0.expected', '7:12 AM')
            ->assertJsonPath('stops_reached', 2);
    }

    // Pages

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
}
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

