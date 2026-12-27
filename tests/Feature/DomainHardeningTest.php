<?php

namespace Tests\Feature;

use App\Models\AuthorizedPickup;
use App\Models\BoardingEvent;
use App\Models\Guardian;
use App\Models\Provider;
use App\Models\Route;
use App\Models\RouteChangeRequest;
use App\Models\StaffAssignment;
use App\Models\Stop;
use App\Models\Student;
use App\Models\Trip;
use App\Models\TripChecklist;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\HandoverService;
use App\Services\TripService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * R6 pickup snapshot, R7 trip start rules, R8 seat capacity, R9 dispatcher "no one at stop",
 * R10 dispatcher dashboard links. Synthetic data only.
 */
class DomainHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Provider $provider;
    private User $admin;
    private User $dispatcher;
    private User $driver;
    private User $attendant;
    private Stop $stop;
    private Route $route;
    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-01 10:00:00');

        $this->provider = Provider::create(['name' => 'Alpha Transport', 'type' => 'school', 'is_active' => true]);
        $this->admin = $this->user(User::ROLE_ADMIN);
        $this->dispatcher = $this->user(User::ROLE_DISPATCHER);
        $this->driver = $this->user(User::ROLE_DRIVER);
        $this->attendant = $this->user(User::ROLE_ATTENDANT);
        $this->stop = Stop::create(['provider_id' => $this->provider->id, 'name' => 'Lalmatia', 'latitude' => 23.758, 'longitude' => 90.368]);
        $this->route = Route::create(['provider_id' => $this->provider->id, 'name' => 'North', 'monthly_fee' => 3500, 'is_active' => true]);
        $this->route->routeStops()->create(['stop_id' => $this->stop->id, 'stop_order' => 1]);
        $this->vehicle = $this->bus(2);
    }

    // R7

    public function test_a_trip_starts_only_on_its_own_date(): void
    {
        foreach ([today()->addDay(), today()->subDay()] as $i => $date) {
            $trip = $this->trip(['trip_date' => $date, 'shift' => $i ? 'morning' : 'afternoon']);
            $this->pass($trip);

            $this->assertStartRefused($trip, 'own date');
        }
    }

    public function test_a_trip_needs_an_active_and_fit_vehicle(): void
    {
        $trip = $this->trip();
        $this->pass($trip);

        $this->vehicle->update(['status' => Vehicle::STATUS_MAINTENANCE]);
        $this->assertStartRefused($trip, 'cannot run');

        $this->vehicle->update(['status' => Vehicle::STATUS_ACTIVE, 'fitness_expiry_date' => today()->subDay()]);
        $this->assertStartRefused($trip, 'cannot run');
    }

    public function test_the_passed_checklist_must_be_from_today_and_can_be_resubmitted_unchanged(): void
    {
        $trip = $this->trip();
        $this->travelTo('2026-11-30 18:00:00');
        $this->submit($trip);
        $this->travelTo('2026-12-01 10:00:00');

        $this->assertStartRefused($trip, 'today');

        $this->submit($trip); // identical answers still count as today's check
        app(TripService::class)->startTrip($trip);

        $this->assertSame(Trip::STATUS_IN_PROGRESS, $trip->status);
    }

    // R8

    public function test_enrolment_counts_approved_route_changes_as_reserved_seats(): void
    {
        $this->assign();
        $this->student('Rider');
        $this->approvedChange($this->student('Mover', ['route_id' => null, 'stop_id' => null]));

        $this->enrol('Late')->assertSessionHasErrors('route_id');
        $this->enrol('Former', Student::STATUS_INACTIVE)->assertSessionHasNoErrors();
    }

    public function test_reactivating_an_inactive_student_needs_a_free_seat(): void
    {
        $this->assign();
        $this->student('One');
        $two = $this->student('Two');
        $gone = $this->student('Gone', ['status' => Student::STATUS_INACTIVE]);
        $form = fn (Student $s) => ['name' => $s->name, 'status' => Student::STATUS_ACTIVE, 'route_id' => $this->route->id, 'stop_id' => $this->stop->id];

        $this->actingAs($this->admin)->put(route('students.update', $gone), $form($gone))->assertSessionHasErrors('route_id');
        $this->assertSame(Student::STATUS_INACTIVE, $gone->fresh()->status);

        // Editing someone who already holds a seat is not blocked by a full bus.
        $this->actingAs($this->admin)->put(route('students.update', $two), $form($two))->assertSessionHasNoErrors();

        $two->update(['status' => Student::STATUS_INACTIVE]);
        $this->actingAs($this->admin)->put(route('students.update', $gone), $form($gone))->assertSessionHasNoErrors();
        $this->assertSame(Student::STATUS_ACTIVE, $gone->fresh()->status);
    }

    public function test_a_crew_cannot_be_assigned_with_a_bus_too_small_for_the_route(): void
    {
        $this->student('One');
        $this->approvedChange($this->student('Mover', ['route_id' => null, 'stop_id' => null]));
        $attendant = User::create(['provider_id' => $this->route->provider_id, 'name' => 'Amy', 'email' => 'amy@test.example', 'password' => 'password', 'role' => User::ROLE_ATTENDANT, 'is_active' => true]);
        $form = fn (Vehicle $bus) => ['route_id' => $this->route->id, 'vehicle_id' => $bus->id, 'driver_id' => $this->driver->id, 'attendant_id' => $attendant->id, 'shift' => 'morning', 'is_active' => 1];

        // SRS F3: one driver and one attendant.
        $this->actingAs($this->admin)->post(route('assignments.store'), ['attendant_id' => null] + $form($this->vehicle))->assertSessionHasErrors('attendant_id');
        $this->assertSame(0, StaffAssignment::count());

        $this->actingAs($this->admin)->post(route('assignments.store'), $form($this->bus(1)))->assertSessionHasErrors('assignment');
        $this->assertSame(0, StaffAssignment::count());

        $this->actingAs($this->admin)->post(route('assignments.store'), $form($this->vehicle))->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->put(route('assignments.update', StaffAssignment::sole()), $form($this->bus(1)))
            ->assertSessionHasErrors('assignment');
        $this->assertSame($this->vehicle->id, StaffAssignment::sole()->vehicle_id);
    }

    public function test_a_vehicle_cannot_be_shrunk_below_its_routes_riders(): void
    {
        $vehicle = $this->bus(5);
        $this->assign($vehicle);
        $this->student('One');
        $this->approvedChange($this->student('Mover', ['route_id' => null, 'stop_id' => null]));
        $form = fn (int $seats) => [
            'registration_number' => $vehicle->registration_number, 'capacity' => $seats,
            'fitness_expiry_date' => today()->addYear()->toDateString(), 'status' => Vehicle::STATUS_ACTIVE,
        ];

        $this->actingAs($this->admin)->put(route('vehicles.update', $vehicle), $form(1))->assertSessionHasErrors('capacity');
        $this->assertSame(5, $vehicle->fresh()->capacity);

        $this->actingAs($this->admin)->put(route('vehicles.update', $vehicle), $form(2))->assertSessionHasNoErrors();
        $this->assertSame(2, $vehicle->fresh()->capacity);
    }

    // R9

    public function test_dispatch_marks_no_one_at_stop_only_without_a_working_attendant(): void
    {
        $event = $this->boarded();
        $button = route('handover.unattended', $event);

        $this->actingAs($this->dispatcher)->get(route('handover.index'))->assertOk()->assertDontSee($button);
        $this->actingAs($this->dispatcher)->post($button)->assertForbidden();

        $this->attendant->update(['is_active' => false]);

        $foreign = Provider::create(['name' => 'Beta', 'type' => 'school', 'is_active' => true]);
        $this->actingAs($this->user(User::ROLE_DISPATCHER, $foreign))->post($button)->assertNotFound();

        $this->actingAs($this->dispatcher)->get(route('handover.index'))->assertSee($button);
        $this->actingAs($this->dispatcher)->post($button)->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame(BoardingEvent::HANDOVER_UNATTENDED, $event->fresh()->handover_status);
        $this->assertSame($this->dispatcher->id, $event->fresh()->unattended_marked_by);
    }

    // R10

    public function test_the_dispatcher_dashboard_links_to_fleet_staff_and_students(): void
    {
        $page = $this->actingAs($this->dispatcher)->get(route('dashboard'))->assertOk();

        foreach (['routes.index', 'vehicles.index', 'staff.index', 'students.index'] as $name) {
            $page->assertSee('href="'.route($name).'"', false);
            $this->actingAs($this->dispatcher)->get(route($name))->assertOk();
        }
    }

    // R6

    public function test_the_pickup_persons_name_survives_deleting_the_pickup(): void
    {
        $event = $this->boarded();
        $guardian = Guardian::create(['user_id' => $this->user(User::ROLE_GUARDIAN)->id, 'provider_id' => $this->provider->id]);
        $pickup = AuthorizedPickup::create([
            'guardian_id' => $guardian->id, 'student_id' => $event->student_id, 'name' => 'Rahima Khatun',
            'relation' => 'Aunt', 'phone' => '01700000000', 'approval_status' => AuthorizedPickup::STATUS_APPROVED,
        ]);

        app(HandoverService::class)->recordFinalHandover($event, $this->attendant, $pickup);

        // The migration fills existing rows and can be rolled back.
        $migration = require database_path('migrations/2026_12_30_000001_add_pickup_snapshot_to_boarding_events_table.php');
        $migration->down();
        $migration->up();

        $pickup->delete();

        $this->assertSame(['Rahima Khatun', 'Aunt'], [$event->fresh()->pickup_name, $event->fresh()->pickup_relation]);
        $this->actingAs($this->dispatcher)->get(route('handover.index'))->assertSee('Rahima Khatun (Aunt)');
    }

    private function user(string $role, ?Provider $provider = null): User
    {
        static $n = 0;
        $n++;

        return User::create([
            'provider_id' => ($provider ?? $this->provider)->id, 'name' => "{$role} {$n}",
            'email' => "u{$n}@test.example", 'password' => 'password', 'role' => $role, 'is_active' => true,
        ]);
    }

    private function bus(int $seats): Vehicle
    {
        static $n = 0;
        $n++;

        return Vehicle::create([
            'provider_id' => $this->provider->id, 'registration_number' => "BUS-{$n}", 'capacity' => $seats,
            'fitness_expiry_date' => today()->addYear(), 'status' => Vehicle::STATUS_ACTIVE,
        ]);
    }

    private function assign(?Vehicle $vehicle = null): StaffAssignment
    {
        return StaffAssignment::create([
            'route_id' => $this->route->id, 'vehicle_id' => ($vehicle ?? $this->vehicle)->id,
            'driver_id' => $this->driver->id, 'shift' => 'morning', 'is_active' => true,
        ]);
    }

    private function student(string $name, array $attributes = []): Student
    {
        return Student::create($attributes + [
            'provider_id' => $this->provider->id, 'route_id' => $this->route->id, 'stop_id' => $this->stop->id,
            'name' => $name, 'status' => Student::STATUS_ACTIVE,
        ]);
    }

    private function enrol(string $name, string $status = Student::STATUS_ACTIVE)
    {
        return $this->actingAs($this->admin)->post(route('students.store'), [
            'name' => $name, 'status' => $status, 'route_id' => $this->route->id, 'stop_id' => $this->stop->id,
        ]);
    }

    private function approvedChange(Student $student): void
    {
        $guardian = Guardian::create(['user_id' => $this->user(User::ROLE_GUARDIAN)->id, 'provider_id' => $this->provider->id]);
        RouteChangeRequest::create([
            'student_id' => $student->id, 'guardian_id' => $guardian->id, 'requested_route_id' => $this->route->id,
            'requested_stop_id' => $this->stop->id, 'effective_date' => today()->addWeek(),
            'status' => RouteChangeRequest::STATUS_APPROVED,
        ]);
    }

    private function trip(array $attributes = []): Trip
    {
        return Trip::create($attributes + [
            'provider_id' => $this->provider->id, 'route_id' => $this->route->id, 'vehicle_id' => $this->vehicle->id,
            'driver_id' => $this->driver->id, 'attendant_id' => $this->attendant->id, 'trip_date' => today(),
            'shift' => 'morning', 'status' => Trip::STATUS_SCHEDULED,
        ]);
    }

    private function boarded(): BoardingEvent
    {
        $trip = $this->trip(['status' => Trip::STATUS_IN_PROGRESS, 'started_at' => now()]);

        return BoardingEvent::create([
            'trip_id' => $trip->id, 'student_id' => $this->student('Arif')->id, 'stop_id' => $this->stop->id,
            'boarding_status' => BoardingEvent::BOARDING_BOARDED, 'handover_status' => BoardingEvent::HANDOVER_PENDING,
            'boarded_at' => now(),
        ]);
    }

    private function pass(Trip $trip): void
    {
        TripChecklist::create(['trip_id' => $trip->id, 'driver_id' => $this->driver->id, 'passed' => true]
            + array_fill_keys(array_keys(TripChecklist::ITEMS), true));
    }

    private function submit(Trip $trip): void
    {
        $this->actingAs($this->driver)
            ->post(route('trips.checklist.store', $trip), array_fill_keys(array_keys(TripChecklist::ITEMS), 1))
            ->assertSessionHasNoErrors();
    }

    private function assertStartRefused(Trip $trip, string $reason): void
    {
        try {
            app(TripService::class)->startTrip($trip);
            $this->fail('The trip started.');
        } catch (DomainException $e) {
            $this->assertStringContainsString($reason, $e->getMessage());
        }

        $this->assertSame(Trip::STATUS_SCHEDULED, $trip->fresh()->status);
    }
}
