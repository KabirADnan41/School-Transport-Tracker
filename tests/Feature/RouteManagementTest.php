<?php

namespace Tests\Feature;

use App\Models\Provider;
use App\Models\Route;
use App\Models\RouteStop;
use App\Models\Stop;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RouteManagementTest extends TestCase
{
    use RefreshDatabase;

    private Provider $provider;
    private User $admin;
    private User $dispatcher;
    private User $driver;
    private User $guardian;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->provider = Provider::firstOrFail();
        $this->admin = User::where('role', User::ROLE_ADMIN)->firstOrFail();
        $this->dispatcher = User::where('role', User::ROLE_DISPATCHER)->firstOrFail();
        $this->driver = User::where('role', User::ROLE_DRIVER)->firstOrFail();
        $this->guardian = User::where('role', User::ROLE_GUARDIAN)->firstOrFail();
    }

    public function test_only_admin_and_dispatcher_can_access_routes(): void
    {
        $this->actingAs($this->admin)->get(route('routes.index'))->assertOk();
        $this->actingAs($this->dispatcher)->get(route('routes.index'))->assertOk();

        $this->actingAs($this->driver)->get(route('routes.index'))->assertForbidden();
        $this->actingAs($this->guardian)->get(route('routes.index'))->assertForbidden();
    }

    public function test_can_create_a_route(): void
    {
        $response = $this->actingAs($this->admin)->post(route('routes.store'), [
            'name' => 'Mirpur Express',
            'monthly_fee' => 3200.00,
            'is_active' => '1',
        ]);

        $route = Route::where('name', 'Mirpur Express')->first();
        $this->assertNotNull($route);
        $this->assertSame($this->provider->id, $route->provider_id);
        $this->assertEquals(3200.00, $route->monthly_fee);
        $this->assertTrue($route->is_active);

        $response->assertRedirect(route('routes.edit', $route));
    }

    public function test_can_update_a_route(): void
    {
        $route = Route::firstOrFail();

        $response = $this->actingAs($this->admin)->put(route('routes.update', $route), [
            'name' => 'Updated Route Line',
            'monthly_fee' => 4500.50,
            'is_active' => '1',
        ]);

        $response->assertRedirect(route('routes.edit', $route));
        $this->assertDatabaseHas('routes', [
            'id' => $route->id,
            'name' => 'Updated Route Line',
            'monthly_fee' => 4500.50,
        ]);
    }

    public function test_can_add_stop_with_scheduled_times(): void
    {
        $route = Route::create([
            'provider_id' => $this->provider->id,
            'name' => 'Test Shuttle',
            'monthly_fee' => 2000,
            'is_active' => true,
        ]);

        $stop = Stop::create([
            'provider_id' => $this->provider->id,
            'name' => 'New Test Stop',
            'latitude' => 23.8103,
            'longitude' => 90.4125,
        ]);

        $response = $this->actingAs($this->dispatcher)->post(route('routes.stops.add', $route), [
            'stop_id' => $stop->id,
            'morning_scheduled_time' => '07:15',
            'afternoon_scheduled_time' => '14:30',
        ]);

        $response->assertRedirect(route('routes.edit', $route));

        $routeStop = RouteStop::where('route_id', $route->id)->where('stop_id', $stop->id)->first();
        $this->assertNotNull($routeStop);
        $this->assertSame(1, $routeStop->stop_order);
        $this->assertSame('07:15:00', $routeStop->morning_scheduled_time);
        $this->assertSame('14:30:00', $routeStop->afternoon_scheduled_time);
    }

    public function test_can_reorder_stops_on_route(): void
    {
        $route = Route::create([
            'provider_id' => $this->provider->id,
            'name' => 'Reorder Route',
            'monthly_fee' => 1500,
            'is_active' => true,
        ]);

        $stopA = Stop::create(['provider_id' => $this->provider->id, 'name' => 'Stop Alpha', 'latitude' => 23.1, 'longitude' => 90.1]);
        $stopB = Stop::create(['provider_id' => $this->provider->id, 'name' => 'Stop Beta', 'latitude' => 23.2, 'longitude' => 90.2]);

        $rsA = $route->routeStops()->create(['stop_id' => $stopA->id, 'stop_order' => 1]);
        $rsB = $route->routeStops()->create(['stop_id' => $stopB->id, 'stop_order' => 2]);

        // Move Stop Beta up
        $response = $this->actingAs($this->admin)->post(route('routes.stops.move', [$route, $rsB, 'up']));
        $response->assertRedirect(route('routes.edit', $route));

        $this->assertSame(1, $rsB->fresh()->stop_order);
        $this->assertSame(2, $rsA->fresh()->stop_order);

        // Move Stop Beta down
        $this->actingAs($this->admin)->post(route('routes.stops.move', [$route, $rsB, 'down']));
        $this->assertSame(2, $rsB->fresh()->stop_order);
        $this->assertSame(1, $rsA->fresh()->stop_order);
    }

    public function test_cannot_delete_stop_with_assigned_students(): void
    {
        // Lalmatia Block D has assigned students from the demo seeder
        $stop = Stop::where('name', 'Lalmatia Block D')->firstOrFail();
        $this->assertTrue($stop->hasAssignedStudents());

        $response = $this->actingAs($this->admin)->delete(route('stops.destroy', $stop));

        $response->assertSessionHasErrors('stop');
        $this->assertDatabaseHas('stops', ['id' => $stop->id]);
    }

    public function test_can_delete_unused_stop_without_assigned_students(): void
    {
        $freeStop = Stop::create([
            'provider_id' => $this->provider->id,
            'name' => 'Unused Free Stop',
            'latitude' => 23.7777,
            'longitude' => 90.3333,
        ]);

        $this->assertFalse($freeStop->hasAssignedStudents());
        $this->assertTrue($freeStop->canBeDeleted());

        $response = $this->actingAs($this->admin)->delete(route('stops.destroy', $freeStop));
        $response->assertSessionHas('status');

        $this->assertDatabaseMissing('stops', ['id' => $freeStop->id]);
    }

    public function test_a_stop_cannot_be_removed_from_a_route_while_its_students_are_assigned_there(): void
    {
        $student = Student::whereNotNull('route_id')->whereNotNull('stop_id')->firstOrFail();
        $route = Route::findOrFail($student->route_id);
        $routeStop = $route->routeStops()->where('stop_id', $student->stop_id)->firstOrFail();
        $student->update(['status' => Student::STATUS_SUSPENDED]); // still assigned

        $this->actingAs($this->dispatcher)->from(route('routes.edit', $route))
            ->delete(route('routes.stops.remove', [$route, $routeStop]))
            ->assertSessionHasErrors('stop');
        $this->assertDatabaseHas('route_stops', ['id' => $routeStop->id]);
        $this->actingAs($this->dispatcher)->followingRedirects()->from(route('routes.edit', $route))
            ->delete(route('routes.stops.remove', [$route, $routeStop]))
            ->assertSee('students of this route are assigned');

        // Students of another route at the same stop do not hold it.
        Student::where('route_id', $route->id)->where('stop_id', $student->stop_id)->update(['route_id' => null]);
        $this->actingAs($this->dispatcher)->delete(route('routes.stops.remove', [$route, $routeStop]))->assertSessionHas('status');
        $this->assertDatabaseMissing('route_stops', ['id' => $routeStop->id]);
    }
}
