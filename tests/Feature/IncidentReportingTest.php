<?php

namespace Tests\Feature;

use App\Models\Incident;
use App\Models\Notification;
use App\Models\Provider;
use App\Models\Route;
use App\Models\Stop;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\DelayCauseAnalyzer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * SRS F16: Incident reporting & resolution.
 *
 * Driver, attendant or dispatcher reports an incident (breakdown, accident, behavior)
 * with description and photo; status moves open -> in_progress -> resolved,
 * and a resolution note is required to resolve it.
 */
class IncidentReportingTest extends TestCase
{
    use RefreshDatabase;

    /** A valid 1x1 PNG, so tests need no GD extension. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private Provider $providerA;
    private Provider $providerB;
    private User $dispatcherA;
    private User $dispatcherB;
    private User $driverA;
    private User $otherDriverA;
    private User $attendantA;
    private User $adminA;
    private User $guardianA;
    private Trip $tripA;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');

        $this->providerA = Provider::create(['name' => 'Alpha Transport', 'type' => 'school', 'is_active' => true]);
        $this->providerB = Provider::create(['name' => 'Beta Transport', 'type' => 'school', 'is_active' => true]);

        $this->dispatcherA = $this->makeUser($this->providerA, User::ROLE_DISPATCHER, 'Dana Dispatch', 'dispatch-a@test.example');
        $this->dispatcherB = $this->makeUser($this->providerB, User::ROLE_DISPATCHER, 'Bob Dispatch', 'dispatch-b@test.example');
        $this->driverA = $this->makeUser($this->providerA, User::ROLE_DRIVER, 'Dan Driver', 'driver-a@test.example');
        $this->otherDriverA = $this->makeUser($this->providerA, User::ROLE_DRIVER, 'Sam Driver', 'driver2-a@test.example');
        $this->attendantA = $this->makeUser($this->providerA, User::ROLE_ATTENDANT, 'Amy Attendant', 'attendant-a@test.example');
        $this->adminA = $this->makeUser($this->providerA, User::ROLE_ADMIN, 'Alice Admin', 'admin-a@test.example');
        $this->guardianA = $this->makeUser($this->providerA, User::ROLE_GUARDIAN, 'Gina Guardian', 'guardian-a@test.example');

        $stop = Stop::create([
            'provider_id' => $this->providerA->id,
            'name' => 'Dhanmondi 27',
            'latitude' => 23.756,
            'longitude' => 90.375,
        ]);

        $route = Route::create([
            'provider_id' => $this->providerA->id,
            'name' => 'Dhanmondi Line',
            'monthly_fee' => 3500,
            'is_active' => true,
        ]);

        $vehicle = Vehicle::create([
            'provider_id' => $this->providerA->id,
            'registration_number' => 'DHAKA-11-2345',
            'capacity' => 30,
            'fitness_expiry_date' => now()->addYear()->toDateString(),
            'status' => Vehicle::STATUS_ACTIVE,
        ]);

        $this->tripA = Trip::create([
            'provider_id' => $this->providerA->id,
            'route_id' => $route->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $this->driverA->id,
            'attendant_id' => $this->attendantA->id,
            'trip_date' => today(),
            'shift' => Trip::SHIFT_MORNING,
            'status' => Trip::STATUS_IN_PROGRESS,
            'started_at' => now()->subMinutes(10),
        ]);

        $this->tripA->tripStops()->create([
            'stop_id' => $stop->id,
            'stop_order' => 1,
            'scheduled_time' => '07:00:00',
        ]);
    }

    public function test_driver_attendant_and_dispatcher_can_report_incidents_with_photo_stored_privately(): void
    {
        $photo = UploadedFile::fake()->createWithContent('tyre.png', base64_decode(self::PNG));

        $this->actingAs($this->driverA)
            ->post(route('incidents.store'), [
                'category' => Incident::CATEGORY_BREAKDOWN,
                'trip_id' => $this->tripA->id,
                'description' => 'Rear tyre punctured near Dhanmondi 27.',
                'photo' => $photo,
            ])
            ->assertRedirect();

        $incident = Incident::sole();
        $this->assertSame(Incident::STATUS_OPEN, $incident->status);
        $this->assertSame(Incident::CATEGORY_BREAKDOWN, $incident->category);
        $this->assertSame($this->driverA->id, $incident->reported_by);
        $this->assertNotNull($incident->photo_path);
        $this->assertStringStartsWith("incidents/{$this->providerA->id}/", $incident->photo_path);

        Storage::disk('local')->assertExists($incident->photo_path);
        Storage::disk('public')->assertMissing($incident->photo_path);

        // Dispatcher was notified.
        $this->assertTrue(Notification::where('user_id', $this->dispatcherA->id)->where('type', 'incident_reported')->exists());
        $this->assertFalse(Notification::where('user_id', $this->dispatcherB->id)->where('type', 'incident_reported')->exists());

        // Photo is served privately to authorized users with no-store headers.
        $photoResponse = $this->actingAs($this->dispatcherA)->get(route('incidents.photo', $incident));
        $photoResponse->assertOk();
        $this->assertStringContainsString('no-store', (string) $photoResponse->headers->get('Cache-Control'));

        // Attendant and dispatcher can also report accident and behavior incidents.
        $this->actingAs($this->attendantA)
            ->post(route('incidents.store'), [
                'category' => Incident::CATEGORY_BEHAVIOR,
                'trip_id' => $this->tripA->id,
                'description' => 'Student refused to stay seated.',
            ])
            ->assertRedirect();

        $this->actingAs($this->dispatcherA)
            ->post(route('incidents.store'), [
                'category' => Incident::CATEGORY_ACCIDENT,
                'description' => 'Minor fender bender reported at depot.',
            ])
            ->assertRedirect();

        $this->assertSame(3, Incident::count());
    }

    public function test_incident_moves_open_to_in_progress_to_resolved_with_required_note(): void
    {
        $this->actingAs($this->driverA)
            ->post(route('incidents.store'), [
                'category' => Incident::CATEGORY_BREAKDOWN,
                'trip_id' => $this->tripA->id,
                'description' => 'Engine overheating.',
            ]);

        $incident = Incident::sole();

        // Cannot resolve directly from open without moving to in_progress first.
        $this->actingAs($this->dispatcherA)
            ->post(route('incidents.resolve', $incident), ['resolution_note' => 'Fixed it'])
            ->assertSessionHasErrors('incident');

        $this->assertSame(Incident::STATUS_OPEN, $incident->fresh()->status);

        // Move open -> in_progress.
        $this->actingAs($this->dispatcherA)
            ->post(route('incidents.in-progress', $incident))
            ->assertRedirect(route('incidents.show', $incident));

        $incident->refresh();
        $this->assertSame(Incident::STATUS_IN_PROGRESS, $incident->status);
        $this->assertNotNull($incident->in_progress_at);

        // Cannot move back to in_progress once already in_progress.
        $this->actingAs($this->dispatcherA)
            ->post(route('incidents.in-progress', $incident))
            ->assertSessionHasErrors('incident');

        // Note is required to resolve (missing or whitespace-only rejected).
        foreach (['', '   '] as $emptyNote) {
            $this->actingAs($this->dispatcherA)
                ->post(route('incidents.resolve', $incident), ['resolution_note' => $emptyNote])
                ->assertSessionHasErrors('resolution_note');
        }
        $this->assertSame(Incident::STATUS_IN_PROGRESS, $incident->fresh()->status);

        // Move in_progress -> resolved with a note.
        $this->actingAs($this->dispatcherA)
            ->post(route('incidents.resolve', $incident), [
                'resolution_note' => 'Replaced coolant hose and dispatched backup bus.',
            ])
            ->assertRedirect(route('incidents.show', $incident));

        $incident->refresh();
        $this->assertSame(Incident::STATUS_RESOLVED, $incident->status);
        $this->assertSame('Replaced coolant hose and dispatched backup bus.', $incident->resolution_note);
        $this->assertSame($this->dispatcherA->id, $incident->resolved_by);
        $this->assertNotNull($incident->resolved_at);

        // Original reporter is notified on resolution.
        $this->assertTrue(Notification::where('user_id', $this->driverA->id)->where('type', 'incident_resolved')->exists());
    }

    public function test_open_and_in_progress_incidents_appear_as_delay_causes_until_resolved(): void
    {
        $incident = Incident::create([
            'provider_id' => $this->providerA->id,
            'trip_id' => $this->tripA->id,
            'reported_by' => $this->driverA->id,
            'category' => Incident::CATEGORY_BREAKDOWN,
            'description' => 'Flat tyre.',
            'status' => Incident::STATUS_OPEN,
        ]);

        $tripStop = $this->tripA->tripStops()->firstOrFail();
        $tripStop->setRelation('trip', $this->tripA);
        $analyzer = app(DelayCauseAnalyzer::class);

        $this->assertContains('incident', array_column($analyzer->analyze($tripStop, 15, CarbonImmutable::now()), 'code'));

        $incident->markInProgress();
        $this->assertContains('incident', array_column($analyzer->analyze($tripStop, 15, CarbonImmutable::now()), 'code'));

        $incident->resolve('Tyre changed.', $this->dispatcherA);
        $this->assertNotContains('incident', array_column($analyzer->analyze($tripStop, 15, CarbonImmutable::now()), 'code'));
    }

    public function test_validation_rejects_invalid_category_missing_description_invalid_photo_and_unassigned_trip(): void
    {
        $this->actingAs($this->driverA)
            ->post(route('incidents.store'), [
                'category' => 'weather',
                'description' => '',
            ])
            ->assertSessionHasErrors(['category', 'description']);

        $svg = UploadedFile::fake()->createWithContent('bad.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        $this->actingAs($this->driverA)
            ->post(route('incidents.store'), [
                'category' => Incident::CATEGORY_ACCIDENT,
                'description' => 'Side mirror clipped.',
                'photo' => $svg,
            ])
            ->assertSessionHasErrors('photo');

        // Driver cannot attach a trip they are not assigned to.
        $this->actingAs($this->otherDriverA)
            ->post(route('incidents.store'), [
                'category' => Incident::CATEGORY_BREAKDOWN,
                'trip_id' => $this->tripA->id,
                'description' => 'Not my trip.',
            ])
            ->assertSessionHasErrors('trip_id');

        $this->assertSame(0, Incident::count());
    }

    public function test_authorization_visibility_and_tenant_isolation(): void
    {
        $incident = Incident::create([
            'provider_id' => $this->providerA->id,
            'trip_id' => $this->tripA->id,
            'reported_by' => $this->driverA->id,
            'category' => Incident::CATEGORY_BEHAVIOR,
            'description' => 'Student altercation on bus.',
            'status' => Incident::STATUS_OPEN,
        ]);

        // Guardians and Admins have no F16 access.
        foreach ([$this->guardianA, $this->adminA] as $user) {
            $this->actingAs($user)->get(route('incidents.index'))->assertForbidden();
            $this->actingAs($user)->get(route('incidents.create'))->assertForbidden();
            $this->actingAs($user)->post(route('incidents.store'), [
                'category' => Incident::CATEGORY_BREAKDOWN,
                'description' => 'Blocked.',
            ])->assertForbidden();
        }

        // Driver and Attendant cannot transition incident status (only Dispatcher).
        foreach ([$this->driverA, $this->attendantA] as $crew) {
            $this->actingAs($crew)->post(route('incidents.in-progress', $incident))->assertForbidden();
            $this->actingAs($crew)->post(route('incidents.resolve', $incident), ['resolution_note' => 'Nope'])->assertForbidden();
        }

        // Assigned driver & attendant can view it; an unrelated driver of the same provider cannot.
        $this->actingAs($this->driverA)->get(route('incidents.show', $incident))->assertOk();
        $this->actingAs($this->attendantA)->get(route('incidents.show', $incident))->assertOk();
        $this->actingAs($this->otherDriverA)->get(route('incidents.show', $incident))->assertNotFound();

        // Provider B dispatcher cannot see or act on Provider A's incident.
        $this->actingAs($this->dispatcherB)->get(route('incidents.index'))
            ->assertOk()
            ->assertDontSee('Student altercation on bus.');
        $this->actingAs($this->dispatcherB)->get(route('incidents.show', $incident))->assertNotFound();
        $this->actingAs($this->dispatcherB)->post(route('incidents.in-progress', $incident))->assertNotFound();
        $this->actingAs($this->dispatcherB)->post(route('incidents.resolve', $incident), ['resolution_note' => 'Foreign'])->assertNotFound();
    }

    private function makeUser(Provider $provider, string $role, string $name, string $email): User
    {
        return User::create([
            'provider_id' => $provider->id,
            'name' => $name,
            'email' => $email,
            'phone' => '017'.random_int(10000000, 99999999),
            'password' => 'password',
            'role' => $role,
            'is_active' => true,
        ]);
    }
}
