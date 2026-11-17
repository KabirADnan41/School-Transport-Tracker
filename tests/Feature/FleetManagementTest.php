<?php

namespace Tests\Feature;

use App\Models\Provider;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FleetManagementTest extends TestCase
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

    public function test_only_admin_and_dispatcher_can_access_fleet(): void
    {
        $this->actingAs($this->admin)->get(route('vehicles.index'))->assertOk();
        $this->actingAs($this->dispatcher)->get(route('vehicles.index'))->assertOk();

        $this->actingAs($this->driver)->get(route('vehicles.index'))->assertForbidden();
        $this->actingAs($this->guardian)->get(route('vehicles.index'))->assertForbidden();
    }

    public function test_can_add_vehicle_to_fleet(): void
    {
        $response = $this->actingAs($this->admin)->post(route('vehicles.store'), [
            'registration_number' => 'DHAKA-METRO-BA-99-9999',
            'capacity' => 36,
            'fitness_expiry_date' => now()->addMonths(6)->toDateString(),
            'status' => Vehicle::STATUS_ACTIVE,
        ]);

        $response->assertRedirect(route('vehicles.index'));

        $vehicle = Vehicle::where('registration_number', 'DHAKA-METRO-BA-99-9999')->first();
        $this->assertNotNull($vehicle);
        $this->assertSame(36, $vehicle->capacity);
        $this->assertSame($this->provider->id, $vehicle->provider_id);
        $this->assertTrue($vehicle->isFitnessValid());
        $this->assertTrue($vehicle->canBeAssigned());
    }

    public function test_rejects_duplicate_registration_number(): void
    {
        $existing = Vehicle::firstOrFail();

        $response = $this->actingAs($this->admin)->post(route('vehicles.store'), [
            'registration_number' => $existing->registration_number,
            'capacity' => 20,
            'fitness_expiry_date' => now()->addYear()->toDateString(),
            'status' => Vehicle::STATUS_ACTIVE,
        ]);

        $response->assertSessionHasErrors('registration_number');
    }

    public function test_can_update_vehicle(): void
    {
        $vehicle = Vehicle::firstOrFail();

        $newDate = now()->addYear()->toDateString();
        $response = $this->actingAs($this->dispatcher)->put(route('vehicles.update', $vehicle), [
            'registration_number' => $vehicle->registration_number,
            'capacity' => 45,
            'fitness_expiry_date' => $newDate,
            'status' => Vehicle::STATUS_ACTIVE,
        ]);

        $response->assertRedirect(route('vehicles.index'));
        $this->assertSame(45, $vehicle->fresh()->capacity);
        $this->assertSame($newDate, $vehicle->fresh()->fitness_expiry_date->toDateString());
    }

    public function test_vehicle_with_expired_fitness_certificate_cannot_be_assigned(): void
    {
        // In the seeder, busC has an expired certificate
        $expiredBus = Vehicle::where('fitness_expiry_date', '<', now())->firstOrFail();

        $this->assertTrue($expiredBus->isExpired());
        $this->assertFalse($expiredBus->isFitnessValid());
        $this->assertFalse($expiredBus->canBeAssigned());
    }

    public function test_cannot_delete_vehicle_with_staff_assignments(): void
    {
        $assignedVehicle = Vehicle::whereHas('staffAssignments')->firstOrFail();

        $response = $this->actingAs($this->admin)->delete(route('vehicles.destroy', $assignedVehicle));

        $response->assertSessionHasErrors('vehicle');
        $this->assertDatabaseHas('vehicles', ['id' => $assignedVehicle->id]);
    }

    public function test_can_delete_unlinked_vehicle(): void
    {
        $freeVehicle = Vehicle::create([
            'provider_id' => $this->provider->id,
            'registration_number' => 'DHAKA-METRO-TEST-0001',
            'capacity' => 25,
            'fitness_expiry_date' => now()->addMonths(6),
            'status' => Vehicle::STATUS_ACTIVE,
        ]);

        $response = $this->actingAs($this->admin)->delete(route('vehicles.destroy', $freeVehicle));
        $response->assertSessionHas('status');

        $this->assertDatabaseMissing('vehicles', ['id' => $freeVehicle->id]);
    }
}
