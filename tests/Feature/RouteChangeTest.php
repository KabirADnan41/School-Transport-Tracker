<?php

namespace Tests\Feature;

use App\Models\BoardingEvent;
use App\Models\Guardian;
use App\Models\Notification;
use App\Models\Provider;
use App\Models\Route;
use App\Models\RouteChangeRequest;
use App\Models\StaffAssignment;
use App\Models\Stop;
use App\Models\Student;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * F19 route change requests (SRS R8). Synthetic data only.
 */
class RouteChangeTest extends TestCase
{
    use RefreshDatabase;

    private Provider $alpha;
    private Provider $beta;
    private User $dispatcher;
    private User $dispatcherB;
    private User $parent;
    private Guardian $guardian;
    private Route $north;
    private Route $south;
    private Stop $n1;
    private Stop $n2;
    private Stop $s1;
    private Student $child;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-01 10:00:00');

        $this->alpha = Provider::create(['name' => 'Alpha Transport', 'type' => 'school', 'is_active' => true]);
        $this->beta = Provider::create(['name' => 'Beta Transport', 'type' => 'school', 'is_active' => true]);

        $this->dispatcher = $this->user($this->alpha, User::ROLE_DISPATCHER, 'dispatch-a@test.example');
        $this->dispatcherB = $this->user($this->beta, User::ROLE_DISPATCHER, 'dispatch-b@test.example');
        $this->parent = $this->user($this->alpha, User::ROLE_GUARDIAN, 'parent@test.example');
        $this->guardian = Guardian::create(['user_id' => $this->parent->id, 'provider_id' => $this->alpha->id]);

        [$this->north, [$this->n1, $this->n2]] = $this->makeRoute($this->alpha, 'North', ['N1', 'N2']);
        [$this->south, [$this->s1]] = $this->makeRoute($this->alpha, 'South', ['S1']);

        $this->child = $this->student('Child', $this->north, $this->n1);
        $this->guardian->students()->attach($this->child);
    }

    // --- submitting ---

    public function test_a_guardian_requests_a_new_route_and_nothing_changes_yet(): void
    {
        $this->actingAs($this->parent)->get(route('route-changes.index'))->assertOk()->assertSee('Child');

        $this->submit()->assertRedirect(route('route-changes.index'))->assertSessionHasNoErrors();

        $change = RouteChangeRequest::sole();
        $this->assertSame(RouteChangeRequest::STATUS_PENDING, $change->status);
        $this->assertSame($this->guardian->id, $change->guardian_id);
        $this->assertSame('2026-12-10', $change->effective_date->toDateString());
        $this->assertSame($this->north->id, $this->child->fresh()->route_id);
    }

    public function test_the_effective_date_must_be_strictly_in_the_future(): void
    {
        foreach (['2026-11-30', '2026-12-01', 'soon', ''] as $date) {
            $this->submit(['effective_date' => $date])->assertSessionHasErrors('effective_date');
        }

        $this->assertSame(0, RouteChangeRequest::count());
    }

    public function test_the_stop_must_be_on_the_route_and_the_route_with_the_provider(): void
    {
        [$foreign, [$f1]] = $this->makeRoute($this->beta, 'Foreign', ['F1']);

        $this->submit(['stop_id' => $this->n2->id])->assertSessionHasErrors('stop_id'); // not on South
        $this->submit(['route_id' => $foreign->id, 'stop_id' => $f1->id])->assertSessionHasErrors('route_id');

        $this->south->update(['is_active' => false]);
        $this->submit()->assertSessionHasErrors('route_id');

        $this->assertSame(0, RouteChangeRequest::count());
    }

    public function test_a_guardian_can_only_ask_for_their_own_enrolled_child(): void
    {
        $other = $this->student('Other', $this->north, $this->n1);
        $this->submit(['student_id' => $other->id])->assertSessionHasErrors('student_id');

        $this->child->update(['status' => Student::STATUS_INACTIVE]);
        $this->submit()->assertSessionHasErrors('student_id');

        $this->assertSame(0, RouteChangeRequest::count());
    }

    public function test_asking_for_the_current_route_and_stop_is_refused(): void
    {
        $this->submit(['route_id' => $this->north->id, 'stop_id' => $this->n1->id])->assertSessionHasErrors('stop_id');
    }

    public function test_only_one_open_request_per_child(): void
    {
        $this->submit()->assertSessionHasNoErrors();
        $this->submit()->assertSessionHasErrors('student_id');

        $this->approve(RouteChangeRequest::sole());
        $this->submit()->assertSessionHasErrors('student_id'); // approved but not applied yet

        $this->assertSame(1, RouteChangeRequest::count());
    }

    // --- roles and tenants ---

    public function test_wrong_roles_get_403(): void
    {
        $change = $this->pending();
        $admin = $this->user($this->alpha, User::ROLE_ADMIN, 'admin@test.example');

        $this->actingAs($admin)->get(route('route-changes.index'))->assertForbidden();
        $this->actingAs($this->dispatcher)->post(route('route-changes.store'), [])->assertForbidden();
        $this->actingAs($this->parent)->post(route('route-changes.approve', $change))->assertForbidden();
        $this->actingAs($this->parent)->post(route('route-changes.reject', $change))->assertForbidden();
        $this->assertSame(RouteChangeRequest::STATUS_PENDING, $change->fresh()->status);
    }

    public function test_another_providers_dispatcher_gets_404_and_sees_nothing(): void
    {
        $change = $this->pending();

        $this->actingAs($this->dispatcherB)->get(route('route-changes.index'))->assertOk()->assertViewHas('open', fn ($open) => $open->isEmpty());
        $this->actingAs($this->dispatcherB)->post(route('route-changes.approve', $change))->assertNotFound();
        $this->actingAs($this->dispatcherB)->post(route('route-changes.reject', $change))->assertNotFound();
        $this->assertSame(RouteChangeRequest::STATUS_PENDING, $change->fresh()->status);
    }

    // --- deciding ---

    public function test_approval_records_who_and_when_notifies_the_guardian_and_does_not_apply(): void
    {
        $change = $this->pending();

        $this->actingAs($this->dispatcher)->get(route('route-changes.index'))->assertOk()->assertSee('South &middot; S1', false);
        $this->approve($change)->assertSessionHasNoErrors();

        $change->refresh();
        $this->assertSame(RouteChangeRequest::STATUS_APPROVED, $change->status);
        $this->assertSame($this->dispatcher->id, $change->decided_by);
        $this->assertNotNull($change->decided_at);
        $this->assertNull($change->applied_at);
        $this->assertSame($this->north->id, $this->child->fresh()->route_id);
        $this->assertSame(1, $this->notices($this->parent));
    }

    public function test_rejection_notifies_the_guardian_and_frees_the_child_for_a_new_request(): void
    {
        $change = $this->pending();

        $this->actingAs($this->dispatcher)->post(route('route-changes.reject', $change))->assertSessionHasNoErrors();

        $this->assertSame(RouteChangeRequest::STATUS_REJECTED, $change->fresh()->status);
        $this->assertSame(1, $this->notices($this->parent));
        $this->approve($change)->assertSessionHasErrors('request'); // already decided
        $this->submit()->assertSessionHasNoErrors();
    }

    public function test_the_last_seat_cannot_be_approved_twice_even_for_a_child_with_no_route_yet(): void
    {
        $this->bus($this->south, 1);
        $newcomer = $this->student('Newcomer', null, null);
        $this->guardian->students()->attach($newcomer);
        $first = $this->pending(['student_id' => $newcomer->id]);
        $second = $this->pending();

        $this->approve($first)->assertSessionHasNoErrors();
        $this->approve($second)->assertSessionHasErrors('request');

        $this->assertSame(RouteChangeRequest::STATUS_PENDING, $second->fresh()->status);
    }

    public function test_a_request_whose_date_has_passed_cannot_be_approved(): void
    {
        $change = $this->pending();
        $change->forceFill(['effective_date' => today()])->save();

        $this->approve($change)->assertSessionHasErrors();

        $this->assertSame(RouteChangeRequest::STATUS_PENDING, $change->fresh()->status);
    }

    public function test_approval_counts_current_riders(): void
    {
        $this->bus($this->south, 1);
        $this->student('Rider', $this->south, $this->s1);

        $this->approve($this->pending())->assertSessionHasErrors('request');
    }

    public function test_a_stop_change_on_the_same_route_does_not_fail_on_capacity(): void
    {
        $this->bus($this->north, 1); // full: the child is the one rider

        $change = $this->pending(['route_id' => $this->north->id, 'stop_id' => $this->n2->id]);
        $this->approve($change)->assertSessionHasNoErrors();
        $this->applyOn('2026-12-10');

        $this->assertSame($this->n2->id, $this->child->fresh()->stop_id);
        $this->assertNotNull($change->fresh()->applied_at);
    }

    public function test_approval_rechecks_the_stop_and_the_guardian_link(): void
    {
        $change = $this->pending();
        $this->south->routeStops()->delete();
        $this->approve($change)->assertSessionHasErrors('request');

        $this->south->routeStops()->create(['stop_id' => $this->s1->id, 'stop_order' => 1]);
        $this->guardian->students()->detach($this->child);
        $this->approve($change)->assertSessionHasErrors('request');

        $this->assertSame(RouteChangeRequest::STATUS_PENDING, $change->fresh()->status);
    }

    // --- applying ---

    public function test_a_change_is_applied_on_its_date_only_and_only_once(): void
    {
        $change = $this->pending();
        $this->approve($change);

        $this->applyOn('2026-12-09');
        $this->assertSame($this->north->id, $this->child->fresh()->route_id);

        $this->applyOn('2026-12-10');
        $this->assertSame($this->south->id, $this->child->fresh()->route_id);
        $this->assertSame($this->s1->id, $this->child->fresh()->stop_id);
        $appliedAt = $change->fresh()->applied_at;
        $notices = Notification::count();

        $this->applyOn('2026-12-11');
        $this->assertTrue($appliedAt->equalTo($change->fresh()->applied_at));
        $this->assertSame($notices, Notification::count());

        $this->submit(['route_id' => $this->north->id, 'stop_id' => $this->n1->id, 'effective_date' => '2026-12-20'])
            ->assertSessionHasNoErrors(); // applied requests are closed
    }

    public function test_undecided_and_rejected_requests_are_never_applied(): void
    {
        $change = $this->pending();
        $this->applyOn('2027-01-01');
        $this->assertSame($this->north->id, $this->child->fresh()->route_id);

        $this->actingAs($this->dispatcher)->post(route('route-changes.reject', $change));
        $this->applyOn('2027-01-02');
        $this->assertSame($this->north->id, $this->child->fresh()->route_id);
    }

    public function test_a_missed_run_catches_up_and_the_blocked_reason_shows_to_both_sides(): void
    {
        $change = $this->pending();
        $this->approve($change);
        $this->south->update(['is_active' => false]);
        $this->applyOn('2026-12-20');

        foreach ([$this->parent, $this->dispatcher] as $user) {
            $this->actingAs($user)->get(route('route-changes.index'))->assertOk()->assertSee('South is not running.');
        }

        $this->south->update(['is_active' => true]);
        $this->applyOn('2026-12-25');
        $this->assertSame($this->south->id, $this->child->fresh()->route_id);
    }

    public function test_a_full_route_blocks_the_change_notifies_once_and_applies_when_a_seat_frees(): void
    {
        $this->bus($this->south, 1);
        $change = $this->pending();
        $this->approve($change);
        $rider = $this->student('Rider', $this->south, $this->s1); // enrolled directly after approval
        Notification::query()->delete();

        $this->applyOn('2026-12-10');
        $this->applyOn('2026-12-11');

        $this->assertNull($change->fresh()->applied_at);
        $this->assertStringContainsString('full', $change->fresh()->blocked_reason);
        $this->assertSame($this->north->id, $this->child->fresh()->route_id);
        $this->assertSame(1, $this->notices($this->dispatcher));
        $this->assertSame(1, $this->notices($this->parent));
        $this->assertSame(0, $this->notices($this->dispatcherB));

        $rider->update(['status' => Student::STATUS_INACTIVE]);
        $this->applyOn('2026-12-12');

        $this->assertSame($this->south->id, $this->child->fresh()->route_id);
        $this->assertNull($change->fresh()->blocked_reason);
    }

    public function test_a_stop_removed_after_approval_blocks_and_the_dispatcher_can_then_reject(): void
    {
        $change = $this->pending();
        $this->approve($change);
        $this->south->routeStops()->delete();

        $this->applyOn('2026-12-10');
        $this->assertNull($change->fresh()->applied_at);
        $this->assertSame($this->north->id, $this->child->fresh()->route_id);

        $this->actingAs($this->dispatcher)->post(route('route-changes.reject', $change))->assertSessionHasNoErrors();
        $this->assertSame(RouteChangeRequest::STATUS_REJECTED, $change->fresh()->status);
    }

    public function test_an_applied_change_cannot_be_rejected(): void
    {
        $change = $this->pending();
        $this->approve($change);
        $this->applyOn('2026-12-10');

        $this->actingAs($this->dispatcher)->post(route('route-changes.reject', $change))->assertSessionHasErrors('request');
        $this->assertSame(RouteChangeRequest::STATUS_APPROVED, $change->fresh()->status);
    }

    public function test_past_trips_and_boarding_records_are_left_alone(): void
    {
        $trip = Trip::create([
            'provider_id' => $this->alpha->id, 'route_id' => $this->north->id,
            'vehicle_id' => $this->bus($this->north, 20)->vehicle_id, 'driver_id' => $this->dispatcher->id,
            'trip_date' => '2026-11-30', 'shift' => 'morning', 'status' => Trip::STATUS_COMPLETED,
        ]);
        $trip->tripStops()->create(['stop_id' => $this->n1->id, 'stop_order' => 1]);
        BoardingEvent::create(['trip_id' => $trip->id, 'student_id' => $this->child->id, 'stop_id' => $this->n1->id, 'boarding_status' => 'boarded']);
        $snapshot = fn () => [DB::table('trips')->get(), DB::table('trip_stops')->get(), DB::table('boarding_events')->get()];
        $before = $snapshot();

        $this->approve($this->pending());
        $this->applyOn('2026-12-10');

        $this->assertEquals($before, $snapshot());
    }

    public function test_changes_are_applied_every_day_before_trips_are_generated(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'route-changes:apply'));

        $this->assertSame('30 4 * * *', $event?->expression);
    }

    // --- fixtures ---

    private function user(Provider $provider, string $role, string $email): User
    {
        return User::create(['provider_id' => $provider->id, 'name' => $email, 'email' => $email, 'password' => 'password', 'role' => $role, 'is_active' => true]);
    }

    /** @return array{0: Route, 1: list<Stop>} */
    private function makeRoute(Provider $provider, string $name, array $stopNames): array
    {
        $route = Route::create(['provider_id' => $provider->id, 'name' => $name, 'monthly_fee' => 1000, 'is_active' => true]);
        $stops = [];

        foreach ($stopNames as $i => $stopName) {
            $stops[] = $stop = Stop::create(['provider_id' => $provider->id, 'name' => $stopName, 'latitude' => 23.7, 'longitude' => 90.4]);
            $route->routeStops()->create(['stop_id' => $stop->id, 'stop_order' => $i + 1]);
        }

        return [$route, $stops];
    }

    private function student(string $name, ?Route $route, ?Stop $stop): Student
    {
        return Student::create(['provider_id' => $this->alpha->id, 'name' => $name, 'status' => Student::STATUS_ACTIVE, 'route_id' => $route?->id, 'stop_id' => $stop?->id]);
    }

    private function bus(Route $route, int $capacity): StaffAssignment
    {
        $vehicle = Vehicle::create([
            'provider_id' => $route->provider_id, 'registration_number' => 'BUS-'.$route->id, 'capacity' => $capacity,
            'fitness_expiry_date' => '2027-12-31', 'status' => Vehicle::STATUS_ACTIVE,
        ]);
        $driver = $this->user($this->alpha, User::ROLE_DRIVER, 'driver-'.$route->id.'@test.example');

        return StaffAssignment::create(['route_id' => $route->id, 'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id, 'shift' => 'morning', 'is_active' => true]);
    }

    private function submit(array $overrides = [])
    {
        return $this->actingAs($this->parent)->from(route('route-changes.index'))->post(route('route-changes.store'), $overrides + [
            'student_id' => $this->child->id, 'route_id' => $this->south->id, 'stop_id' => $this->s1->id, 'effective_date' => '2026-12-10',
        ]);
    }

    private function pending(array $overrides = []): RouteChangeRequest
    {
        $this->submit($overrides)->assertSessionHasNoErrors();

        return RouteChangeRequest::latest('id')->first();
    }

    private function approve(RouteChangeRequest $change)
    {
        return $this->actingAs($this->dispatcher)->post(route('route-changes.approve', $change));
    }

    private function applyOn(string $date): void
    {
        $this->travelTo($date.' 04:30:00');
        $this->artisan('route-changes:apply')->assertSuccessful();
    }

    private function notices(User $user): int
    {
        return Notification::where('user_id', $user->id)->count();
    }
}
