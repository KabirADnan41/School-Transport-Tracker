<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Holiday;
use App\Models\Notification;
use App\Models\Provider;
use App\Models\Route;
use App\Models\RouteStop;
use App\Models\StaffAssignment;
use App\Models\Stop;
use App\Models\Trip;
use App\Models\TripStop;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\DelayCauseAnalyzer;
use App\Services\NotificationService;
use App\Services\TripService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * SRS F6: "Dispatcher clicks 'Generate trips' to create morning and afternoon trips for every
 * active route for a chosen date; holidays are skipped and duplicate trips are prevented."
 *
 * Holidays come from each provider's own `holidays` table (owner decision); see HolidayTest for
 * managing them. Synthetic data only; independent of the demo seeder.
 */
class TripGenerationTest extends TestCase
{
    use RefreshDatabase;

    private const MONDAY = '2026-11-16';
    private const FRIDAY = '2026-11-20';
    private const FIT_UNTIL = '2027-12-31';
    private const EXPIRED = '2026-11-01';

    private Provider $alpha;
    private Provider $beta;

    protected function setUp(): void
    {
        parent::setUp();

        config(['transport.operating_days' => [0, 1, 2, 3, 4]]); // Sunday to Thursday

        $this->alpha = $this->provider('Alpha Transport');
        $this->beta = $this->provider('Beta Transport');
    }

    // ---- what is generated ---------------------------------------------------------------

    public function test_morning_and_afternoon_trips_are_created_for_the_chosen_date(): void
    {
        $route = $this->route($this->alpha, 'North Line');
        $this->crew($route, 'north');

        $result = $this->generate($this->alpha);

        $this->assertCount(2, $result['created']);

        $morning = Trip::where('route_id', $route->id)->where('shift', 'morning')->sole();
        $this->assertSame(self::MONDAY, $morning->trip_date->toDateString());
        $this->assertSame($this->alpha->id, $morning->provider_id);
        $this->assertSame(Trip::STATUS_SCHEDULED, $morning->status);
        $this->assertNotNull($morning->vehicle_id);
        $this->assertNotNull($morning->driver_id);
    }

    public function test_morning_stops_run_forward_and_afternoon_stops_in_reverse_with_their_own_times(): void
    {
        $route = $this->route($this->alpha, 'North Line', stops: 3);
        $this->crew($route, 'north');
        $this->generate($this->alpha);

        $morning = Trip::where('route_id', $route->id)->where('shift', 'morning')->sole();
        $afternoon = Trip::where('route_id', $route->id)->where('shift', 'afternoon')->sole();

        $this->assertSame(
            ['North Line Stop 1', 'North Line Stop 2', 'North Line Stop 3'],
            $morning->tripStops()->orderBy('stop_order')->get()->map(fn ($ts) => $ts->stop->name)->all(),
        );
        $this->assertSame(
            ['07:00:00', '08:00:00', '09:00:00'],
            $morning->tripStops()->orderBy('stop_order')->pluck('scheduled_time')->all(),
        );
        $this->assertSame(
            ['North Line Stop 3', 'North Line Stop 2', 'North Line Stop 1'],
            $afternoon->tripStops()->orderBy('stop_order')->get()->map(fn ($ts) => $ts->stop->name)->all(),
        );
        $this->assertSame(
            ['14:00:00', '15:00:00', '16:00:00'],
            $afternoon->tripStops()->orderBy('stop_order')->pluck('scheduled_time')->all(),
        );
    }

    // ---- operating days ---------------------------------------------------------------------

    public function test_nothing_is_generated_on_a_non_operating_weekday(): void
    {
        $route = $this->route($this->alpha, 'North Line');
        $this->crew($route, 'north');

        $result = $this->generate($this->alpha, self::FRIDAY);

        $this->assertCount(0, $result['created']);
        $this->assertSame(0, Trip::count());
        $this->assertStringContainsString('not an operating day', implode(' ', $result['skipped']));
    }

    public function test_operating_days_come_from_configuration(): void
    {
        config(['transport.operating_days' => [5]]); // Friday only
        $route = $this->route($this->alpha, 'North Line');
        $this->crew($route, 'north');

        $this->assertCount(2, $this->generate($this->alpha, self::FRIDAY)['created']);
        $this->assertCount(0, $this->generate($this->alpha, self::MONDAY)['created']);
    }

    // ---- holidays (per provider) ---------------------------------------------------------------

    public function test_nothing_is_generated_on_the_providers_holiday_and_the_reason_names_it(): void
    {
        $this->crew($this->route($this->alpha, 'North Line'), 'north');
        $this->holiday($this->alpha, self::MONDAY, 'Founders Day');

        $result = $this->generate($this->alpha);

        $this->assertCount(0, $result['created']);
        $this->assertSame(0, Trip::count());
        $this->assertStringContainsString('is a holiday (Founders Day)', implode(' ', $result['skipped']));
    }

    public function test_another_providers_holiday_does_not_stop_generation(): void
    {
        $this->crew($this->route($this->alpha, 'Alpha Line'), 'alpha');
        $this->crew($this->route($this->beta, 'Beta Line'), 'beta');
        $this->holiday($this->alpha, self::MONDAY, 'Alpha Only');

        $this->assertCount(0, $this->generate($this->alpha)['created']);
        $this->assertCount(2, $this->generate($this->beta)['created']);
        $this->assertSame(0, Trip::where('provider_id', $this->alpha->id)->count());
    }

    public function test_a_holiday_on_another_date_does_not_affect_the_day(): void
    {
        $this->crew($this->route($this->alpha, 'North Line'), 'north');
        $this->holiday($this->alpha, '2026-11-17', 'Tuesday Off');

        $this->assertCount(2, $this->generate($this->alpha)['created']);
    }

    public function test_repeated_runs_on_a_holiday_stay_empty_and_removing_it_allows_generation(): void
    {
        $this->crew($this->route($this->alpha, 'North Line'), 'north');
        $holiday = $this->holiday($this->alpha, self::MONDAY, 'Founders Day');

        $this->generate($this->alpha);
        $this->generate($this->alpha);
        $this->assertSame(0, Trip::count());

        $holiday->delete();

        $this->assertCount(2, $this->generate($this->alpha)['created']);
        $this->assertCount(0, $this->generate($this->alpha)['created']); // and stays idempotent
        $this->assertSame(2, Trip::count());
    }

    public function test_the_generate_button_reports_the_holiday(): void
    {
        $this->crew($this->route($this->alpha, 'North Line'), 'north');
        $this->holiday($this->alpha, self::MONDAY, 'Founders Day');
        $dispatcher = $this->staff($this->alpha, User::ROLE_DISPATCHER, 'dispatch@test.example');

        $this->actingAs($dispatcher)
            ->post(route('trips.generate'), ['date' => self::MONDAY])
            ->assertRedirect(route('trips.index', ['date' => self::MONDAY]))
            ->assertSessionHas('status', fn ($status) => str_contains($status, '0 trip(s) scheduled'))
            ->assertSessionHas('details', fn ($details) => collect($details)->contains(
                fn ($line) => str_contains($line, 'is a holiday (Founders Day)'),
            ));

        $this->assertSame(0, Trip::count());
    }

    public function test_adding_a_holiday_after_generation_warns_that_existing_trips_are_unchanged(): void
    {
        $this->crew($this->route($this->alpha, 'North Line'), 'north');
        $this->crew($this->route($this->beta, 'Beta Line'), 'beta');
        $this->generate($this->alpha);
        $this->generate($this->beta);
        $dispatcher = $this->staff($this->alpha, User::ROLE_DISPATCHER, 'dispatch@test.example');

        $this->actingAs($dispatcher)
            ->post(route('holidays.store'), ['date' => self::MONDAY, 'name' => 'Late Holiday'])
            ->assertSessionHas('status', fn ($s) => str_contains($s, '2 trip(s) already scheduled')); // alpha's two, not beta's

        $this->assertSame(2, Trip::where('provider_id', $this->alpha->id)->count()); // nothing was cancelled or deleted

        // A cancelled trip is not "already scheduled" and is not counted.
        Holiday::query()->delete();
        Trip::where('provider_id', $this->alpha->id)->where('shift', Trip::SHIFT_AFTERNOON)->update(['status' => Trip::STATUS_CANCELLED]);

        $this->actingAs($dispatcher)
            ->post(route('holidays.store'), ['date' => self::MONDAY, 'name' => 'Late Holiday'])
            ->assertSessionHas('status', fn ($s) => str_contains($s, '1 trip(s) already scheduled'));
    }

    public function test_the_scheduled_command_also_skips_holidays_for_that_provider_only(): void
    {
        $this->crew($this->route($this->alpha, 'Alpha Line'), 'alpha');
        $this->crew($this->route($this->beta, 'Beta Line'), 'beta');
        $this->holiday($this->alpha, self::MONDAY, 'Alpha Only');

        $this->artisan('trips:generate', ['--date' => self::MONDAY])->assertSuccessful();

        $this->assertSame(0, Trip::where('provider_id', $this->alpha->id)->count());
        $this->assertSame(2, Trip::where('provider_id', $this->beta->id)->count());
    }

    // ---- duplicates ----------------------------------------------------------------------------

    public function test_running_generation_twice_does_not_duplicate_trips(): void
    {
        $route = $this->route($this->alpha, 'North Line');
        $this->crew($route, 'north');

        $this->generate($this->alpha);
        $second = $this->generate($this->alpha);

        $this->assertCount(0, $second['created']);
        $this->assertSame(2, Trip::count());
        $this->assertSame(6, TripStop::count()); // 2 trips x 3 stops, not doubled
        $this->assertStringContainsString('already scheduled', implode(' ', $second['skipped']));
    }

    public function test_the_database_refuses_a_second_trip_for_the_same_route_date_and_shift(): void
    {
        $route = $this->route($this->alpha, 'North Line');
        $this->crew($route, 'north');
        $this->generate($this->alpha);

        $this->expectException(UniqueConstraintViolationException::class);

        $existing = Trip::where('route_id', $route->id)->where('shift', 'morning')->sole();
        Trip::create($existing->only(['provider_id', 'route_id', 'vehicle_id', 'driver_id', 'shift', 'status', 'trip_date']));
    }

    public function test_a_concurrent_duplicate_insert_is_absorbed_instead_of_failing(): void
    {
        $route = $this->route($this->alpha, 'North Line');
        $this->crew($route, 'north');

        // Simulates losing the race for the morning trip only: that insert hits the unique key.
        $racing = new class(app(DelayCauseAnalyzer::class), app(NotificationService::class), app(\App\Services\ReconciliationService::class)) extends TripService
        {
            protected function createTrip(int $providerId, StaffAssignment $assignment, CarbonImmutable $date): Trip
            {
                if ($assignment->shift === 'morning') {
                    throw new UniqueConstraintViolationException('testing', 'insert into "trips"', [], new \Exception('UNIQUE constraint failed'));
                }

                return parent::createTrip($providerId, $assignment, $date);
            }
        };

        $result = $racing->generateDailyTrips($this->alpha->id, CarbonImmutable::parse(self::MONDAY));

        // The collision is reported and does not stop the rest of the run.
        $this->assertCount(1, $result['created']);
        $this->assertSame('afternoon', $result['created'][0]->shift);
        $this->assertStringContainsString('North Line (morning): already scheduled', implode(' ', $result['skipped']));
        $this->assertSame(1, Trip::count());
    }

    // ---- invalid or unavailable resources ---------------------------------------------------------

    public function test_inactive_routes_get_no_trips_and_are_not_reported(): void
    {
        $route = $this->route($this->alpha, 'Closed Line', active: false);
        $this->crew($route, 'closed');

        $result = $this->generate($this->alpha);

        $this->assertSame(0, Trip::count());
        $this->assertStringNotContainsString('Closed Line', implode(' ', $result['skipped']));
    }

    public function test_an_active_route_without_any_assignment_is_reported_for_both_shifts(): void
    {
        $this->route($this->alpha, 'Orphan Line');

        $result = $this->generate($this->alpha);

        $this->assertSame(0, Trip::count());
        $skipped = implode("\n", $result['skipped']);
        $this->assertStringContainsString('Orphan Line (morning): no active staff assignment', $skipped);
        $this->assertStringContainsString('Orphan Line (afternoon): no active staff assignment', $skipped);
    }

    public function test_a_route_staffed_for_one_shift_only_reports_the_other(): void
    {
        $route = $this->route($this->alpha, 'Half Line');
        $this->assign($route, $this->vehicle($this->alpha, 'HALF-1'), $this->driver($this->alpha, 'half@test.example'), 'morning');

        $result = $this->generate($this->alpha);

        $this->assertCount(1, $result['created']);
        $skipped = implode("\n", $result['skipped']);
        $this->assertStringContainsString('Half Line (afternoon): no active staff assignment', $skipped);
        $this->assertStringNotContainsString('Half Line (morning)', $skipped);
    }

    public function test_an_inactive_assignment_is_ignored_and_reported_as_unstaffed(): void
    {
        $route = $this->route($this->alpha, 'Paused Line');
        $this->assign($route, $this->vehicle($this->alpha, 'PAUSE-1'), $this->driver($this->alpha, 'pause@test.example'), 'morning', active: false);

        $result = $this->generate($this->alpha);

        $this->assertSame(0, Trip::count());
        $this->assertStringContainsString('Paused Line (morning): no active staff assignment', implode("\n", $result['skipped']));
    }

    public function test_a_vehicle_with_an_expired_certificate_is_skipped_and_dispatch_is_alerted_once(): void
    {
        $route = $this->route($this->alpha, 'Unfit Line');
        $this->assign($route, $this->vehicle($this->alpha, 'OLD-1', self::EXPIRED), $this->driver($this->alpha, 'unfit@test.example'), 'morning');

        $first = $this->generate($this->alpha);
        $this->generate($this->alpha);

        $this->assertSame(0, Trip::count());
        $this->assertStringContainsString('not fit to run', implode(' ', $first['skipped']));
        $this->assertSame(1, Alert::where('type', Alert::TYPE_VEHICLE_UNFIT)->count());
    }

    public function test_a_vehicle_in_maintenance_is_skipped(): void
    {
        $route = $this->route($this->alpha, 'Workshop Line');
        $this->assign($route, $this->vehicle($this->alpha, 'FIX-1', self::FIT_UNTIL, 'maintenance'), $this->driver($this->alpha, 'fix@test.example'), 'morning');

        $result = $this->generate($this->alpha);

        $this->assertSame(0, Trip::count());
        $this->assertStringContainsString('not fit to run', implode(' ', $result['skipped']));
    }

    public function test_an_inactive_driver_is_skipped(): void
    {
        $route = $this->route($this->alpha, 'Driverless Line');
        $this->assign($route, $this->vehicle($this->alpha, 'DRV-1'), $this->driver($this->alpha, 'gone@test.example', active: false), 'morning');

        $result = $this->generate($this->alpha);

        $this->assertSame(0, Trip::count());
        $this->assertStringContainsString('driver is inactive', implode(' ', $result['skipped']));
    }

    public function test_a_route_with_no_stops_is_skipped(): void
    {
        $route = $this->route($this->alpha, 'Empty Line', stops: 0);
        $this->crew($route, 'empty');

        $result = $this->generate($this->alpha);

        $this->assertSame(0, Trip::count());
        $this->assertStringContainsString('has no stops', implode(' ', $result['skipped']));
    }

    // ---- tenant isolation ------------------------------------------------------------------------------

    public function test_generating_for_one_provider_never_touches_another_providers_routes(): void
    {
        $this->crew($this->route($this->alpha, 'Alpha Line'), 'alpha');
        $this->crew($this->route($this->beta, 'Beta Line'), 'beta');

        $result = $this->generate($this->alpha);

        $this->assertCount(2, $result['created']);
        $this->assertSame(0, Trip::where('provider_id', $this->beta->id)->count());
        $this->assertStringNotContainsString('Beta Line', implode(' ', $result['skipped']));
    }

    public function test_an_assignment_using_another_providers_vehicle_or_driver_is_refused(): void
    {
        $route = $this->route($this->alpha, 'Mixed Line');
        $this->assign($route, $this->vehicle($this->beta, 'BETA-BUS'), $this->driver($this->alpha, 'mixed@test.example'), 'morning');
        $this->assign($route, $this->vehicle($this->alpha, 'ALPHA-BUS'), $this->driver($this->beta, 'foreign@test.example'), 'afternoon');

        $result = $this->generate($this->alpha);

        $this->assertSame(0, Trip::count());
        $this->assertStringContainsString('belongs to another provider', implode(' ', $result['skipped']));
    }

    public function test_an_attendant_from_another_provider_is_refused(): void
    {
        $route = $this->route($this->alpha, 'Crewed Line');
        $assignment = $this->assign($route, $this->vehicle($this->alpha, 'CREW-1'), $this->driver($this->alpha, 'crew@test.example'), 'morning');
        $assignment->update(['attendant_id' => $this->staff($this->beta, User::ROLE_ATTENDANT, 'foreign-att@test.example')->id]);

        $result = $this->generate($this->alpha);

        $this->assertSame(0, Trip::count());
        $this->assertStringContainsString('belongs to another provider', implode(' ', $result['skipped']));
    }

    public function test_no_trip_is_created_without_a_working_attendant(): void
    {
        $route = $this->route($this->alpha, 'Crewed Line');
        $assignment = $this->assign($route, $this->vehicle($this->alpha, 'CREW-1'), $this->driver($this->alpha, 'crew@test.example'), 'morning');
        $attendant = $assignment->attendant;
        $dispatcher = $this->staff($this->alpha, User::ROLE_DISPATCHER, 'crew-dispatch@test.example');
        $this->staff($this->beta, User::ROLE_DISPATCHER, 'other-dispatch@test.example');

        foreach ([['is_active' => false], ['is_active' => true, 'role' => User::ROLE_DRIVER], null] as $change) {
            $change === null ? $assignment->update(['attendant_id' => null]) : $attendant->update($change);

            $result = $this->generate($this->alpha);

            $this->assertSame(0, Trip::count());
            $this->assertStringContainsString('no working attendant', implode(' ', $result['skipped']));
        }

        // Three runs for the same route, shift and date: one notification, to this provider only.
        $this->assertSame([$dispatcher->id], Notification::where('type', 'crew_missing')->pluck('user_id')->all());
        $this->assertStringContainsString('Crewed Line (morning)', Notification::where('type', 'crew_missing')->value('title'));
    }

    // ---- dispatcher button (HTTP) -------------------------------------------------------------------------

    public function test_a_dispatcher_generates_trips_for_their_own_provider_only(): void
    {
        $this->crew($this->route($this->alpha, 'Alpha Line'), 'alpha');
        $this->route($this->alpha, 'Orphan Line');
        $this->crew($this->route($this->beta, 'Beta Line'), 'beta');
        $dispatcher = $this->staff($this->alpha, User::ROLE_DISPATCHER, 'dispatch@test.example');

        $this->actingAs($dispatcher)
            ->post(route('trips.generate'), ['date' => self::MONDAY])
            ->assertRedirect(route('trips.index', ['date' => self::MONDAY]))
            ->assertSessionHas('status', fn ($status) => str_contains($status, '2 trip(s) scheduled'))
            ->assertSessionHas('details', fn ($details) => collect($details)->contains(
                fn ($line) => str_contains($line, 'Orphan Line (morning): no active staff assignment'),
            ));

        $this->assertSame(2, Trip::where('provider_id', $this->alpha->id)->count());
        $this->assertSame(0, Trip::where('provider_id', $this->beta->id)->count());
    }

    public function test_the_generate_request_validates_the_date(): void
    {
        $dispatcher = $this->staff($this->alpha, User::ROLE_DISPATCHER, 'dispatch@test.example');

        $this->actingAs($dispatcher)->post(route('trips.generate'), ['date' => '16/11/2026'])->assertSessionHasErrors('date');
        $this->actingAs($dispatcher)->post(route('trips.generate'), [])->assertSessionHasErrors('date');
    }

    public function test_guardians_drivers_and_guests_cannot_generate_trips(): void
    {
        $this->crew($this->route($this->alpha, 'Alpha Line'), 'alpha');

        $this->post(route('trips.generate'), ['date' => self::MONDAY])->assertRedirect(route('login'));

        foreach ([User::ROLE_GUARDIAN, User::ROLE_DRIVER, User::ROLE_ATTENDANT] as $role) {
            $this->actingAs($this->staff($this->alpha, $role, "{$role}@test.example"))
                ->post(route('trips.generate'), ['date' => self::MONDAY])
                ->assertForbidden();
        }

        $this->assertSame(0, Trip::count());
    }

    // ---- automatic scheduling -----------------------------------------------------------------------------------

    public function test_the_generate_command_creates_trips_for_every_active_provider(): void
    {
        $this->crew($this->route($this->alpha, 'Alpha Line'), 'alpha');
        $this->crew($this->route($this->beta, 'Beta Line'), 'beta');
        $dormant = $this->provider('Dormant Transport', active: false);
        $this->crew($this->route($dormant, 'Dormant Line'), 'dormant');

        $this->artisan('trips:generate', ['--date' => self::MONDAY])->assertSuccessful();

        $this->assertSame(2, Trip::where('provider_id', $this->alpha->id)->count());
        $this->assertSame(2, Trip::where('provider_id', $this->beta->id)->count());
        $this->assertSame(0, Trip::where('provider_id', $dormant->id)->count());
    }

    public function test_the_generate_command_can_target_one_provider_and_is_safe_to_rerun(): void
    {
        $this->crew($this->route($this->alpha, 'Alpha Line'), 'alpha');
        $this->crew($this->route($this->beta, 'Beta Line'), 'beta');

        $this->artisan('trips:generate', ['--date' => self::MONDAY, '--provider' => $this->alpha->id])->assertSuccessful();
        $this->artisan('trips:generate', ['--date' => self::MONDAY, '--provider' => $this->alpha->id])->assertSuccessful();

        $this->assertSame(2, Trip::count());
        $this->assertSame(0, Trip::where('provider_id', $this->beta->id)->count());
    }

    public function test_generation_is_scheduled_daily_at_five_without_overlap(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'trips:generate'));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('0 5 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------

    private function holiday(Provider $provider, string $date, string $name): Holiday
    {
        return Holiday::create(['provider_id' => $provider->id, 'date' => $date, 'name' => $name]);
    }

    private function provider(string $name, bool $active = true): Provider
    {
        return Provider::create(['name' => $name, 'type' => 'school', 'is_active' => $active]);
    }

    private function route(Provider $provider, string $name, bool $active = true, int $stops = 3): Route
    {
        $route = Route::create(['provider_id' => $provider->id, 'name' => $name, 'monthly_fee' => 1000, 'is_active' => $active]);

        for ($i = 1; $i <= $stops; $i++) {
            $stop = Stop::create([
                'provider_id' => $provider->id,
                'name' => "{$name} Stop {$i}",
                'latitude' => 23.70 + $i / 100,
                'longitude' => 90.40,
            ]);

            RouteStop::create([
                'route_id' => $route->id,
                'stop_id' => $stop->id,
                'stop_order' => $i,
                'morning_scheduled_time' => sprintf('%02d:00:00', 6 + $i),
                'afternoon_scheduled_time' => sprintf('%02d:00:00', 17 - $i),
            ]);
        }

        return $route;
    }

    private function vehicle(Provider $provider, string $registration, ?string $fitUntil = self::FIT_UNTIL, string $status = 'active'): Vehicle
    {
        return Vehicle::create([
            'provider_id' => $provider->id,
            'registration_number' => $registration,
            'capacity' => 30,
            'fitness_expiry_date' => $fitUntil,
            'status' => $status,
        ]);
    }

    private function staff(Provider $provider, string $role, string $email, bool $active = true): User
    {
        return User::create([
            'provider_id' => $provider->id,
            'name' => ucfirst($role).' '.$email,
            'email' => $email,
            'password' => 'password',
            'role' => $role,
            'is_active' => $active,
        ]);
    }

    private function driver(Provider $provider, string $email, bool $active = true): User
    {
        return $this->staff($provider, User::ROLE_DRIVER, $email, $active);
    }

    private function assign(Route $route, Vehicle $vehicle, User $driver, string $shift, bool $active = true): StaffAssignment
    {
        return StaffAssignment::create([
            'route_id' => $route->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'attendant_id' => $this->staff(Provider::findOrFail($route->provider_id), User::ROLE_ATTENDANT, "att-{$driver->id}-{$shift}-{$route->id}@test.example")->id,
            'shift' => $shift,
            'is_active' => $active,
        ]);
    }

    /** A healthy morning and afternoon assignment with its own vehicles and drivers. */
    private function crew(Route $route, string $tag): void
    {
        $provider = Provider::findOrFail($route->provider_id);

        foreach (['morning', 'afternoon'] as $shift) {
            $this->assign(
                $route,
                $this->vehicle($provider, strtoupper("{$tag}-{$shift}")),
                $this->driver($provider, "{$tag}-{$shift}@test.example"),
                $shift,
            );
        }
    }

    /** @return array{created: list<Trip>, skipped: list<string>} */
    private function generate(Provider $provider, string $date = self::MONDAY): array
    {
        return app(TripService::class)->generateDailyTrips($provider->id, CarbonImmutable::parse($date));
    }
}
