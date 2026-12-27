<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\AuthorizedPickup;
use App\Models\BoardingEvent;
use App\Models\Guardian;
use App\Models\HandoverCaseNote;
use App\Models\Notification;
use App\Models\PinLockClearance;
use App\Models\Provider;
use App\Models\Route;
use App\Models\Stop;
use App\Models\Student;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\HandoverService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * SRS F14: Verified handover. A child is released only against a guardian's daily PIN or an approved
 * pickup person; three wrong PINs lock handover and alert the dispatcher until the dispatcher clears it.
 */
class VerifiedHandoverTest extends TestCase
{
    use RefreshDatabase;

    private Provider $providerA;
    private User $dispatcherA;
    private User $dispatcherB;
    private User $attendantA;
    private Guardian $guardianA;
    private Student $studentA;
    private Trip $tripA;
    private BoardingEvent $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setTime(14, 0));

        $this->providerA = Provider::create(['name' => 'Alpha Transport', 'type' => 'school', 'is_active' => true]);
        $providerB = Provider::create(['name' => 'Beta Transport', 'type' => 'school', 'is_active' => true]);

        $this->dispatcherA = $this->makeUser($this->providerA, User::ROLE_DISPATCHER, 'Dana', 'dispatch-a@test.example');
        $this->dispatcherB = $this->makeUser($providerB, User::ROLE_DISPATCHER, 'Bob', 'dispatch-b@test.example');
        $this->attendantA = $this->makeUser($this->providerA, User::ROLE_ATTENDANT, 'Amy', 'attendant-a@test.example');
        $driver = $this->makeUser($this->providerA, User::ROLE_DRIVER, 'Dan', 'driver-a@test.example');

        $this->guardianA = $this->makeGuardian('Gina', 'gina@test.example');

        $stop = Stop::create(['provider_id' => $this->providerA->id, 'name' => 'Block D', 'latitude' => 23.7, 'longitude' => 90.3]);
        $route = Route::create(['provider_id' => $this->providerA->id, 'name' => 'Dhanmondi Line', 'monthly_fee' => 3500, 'is_active' => true]);
        $vehicle = Vehicle::create([
            'provider_id' => $this->providerA->id,
            'registration_number' => 'DHAKA-11-2345',
            'capacity' => 30,
            'fitness_expiry_date' => now()->addYear()->toDateString(),
            'status' => Vehicle::STATUS_ACTIVE,
        ]);

        $this->studentA = Student::create([
            'provider_id' => $this->providerA->id, 'route_id' => $route->id, 'stop_id' => $stop->id,
            'name' => 'Arif Ahmed', 'grade' => '5', 'status' => Student::STATUS_ACTIVE,
        ]);
        $this->guardianA->students()->attach($this->studentA);

        $this->tripA = Trip::create([
            'provider_id' => $this->providerA->id, 'route_id' => $route->id, 'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id, 'attendant_id' => $this->attendantA->id, 'trip_date' => today(),
            'shift' => Trip::SHIFT_AFTERNOON, 'status' => Trip::STATUS_IN_PROGRESS, 'started_at' => now(),
        ]);

        $this->event = $this->board($this->studentA);
    }

    public function test_only_the_guardian_sees_their_daily_pin_and_it_is_never_stored(): void
    {
        $pin = $this->pin($this->guardianA);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $pin);

        $response = $this->actingAs($this->guardianA->user)->get(route('handover.pin'))
            ->assertOk()
            ->assertViewHas('pin', $pin)
            ->assertSee($pin)
            ->assertSee('Arif Ahmed');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $this->assertNull($this->guardianA->fresh()->daily_pin);

        $other = $this->makeGuardian('Omar', 'omar@test.example');
        $this->actingAs($other->user)->get(route('handover.pin'))->assertViewHas('pin', $this->pin($other));

        foreach ([$this->attendantA, $this->dispatcherA] as $user) {
            $this->actingAs($user)->get(route('handover.pin'))->assertForbidden();
        }

        // A new day gives a different set of PINs (several guardians, so one chance repeat cannot fail the test).
        $guardians = [$this->guardianA, $other, $this->makeGuardian('Nila', 'nila@test.example')];
        $today = array_map($this->pin(...), $guardians);
        $this->travel(1)->days();
        $this->assertNotSame($today, array_map($this->pin(...), $guardians));
    }

    public function test_attendant_releases_the_child_with_the_guardians_pin(): void
    {
        $this->actingAs($this->attendantA)->followingRedirects()
            ->from(route('handover.index'))
            ->post(route('handover.verify', $this->event), ['pin' => $this->wrongPin($this->guardianA)])
            ->assertSee('pattern="\d{4}"', false)
            ->assertSee('id="pin-error-'.$this->event->id.'"', false)
            ->assertSee('Wrong PIN. 2 tries left.');

        $this->guardianA->update(['failed_pin_attempts' => 2]);

        $this->verify(['pin' => $this->pin($this->guardianA)])->assertSessionHasNoErrors()->assertSessionHas('status');

        $event = $this->event->fresh();
        $this->assertSame(BoardingEvent::HANDOVER_VERIFIED, $event->handover_status);
        $this->assertNotNull($event->dropped_off_at);
        $this->assertSame(BoardingEvent::METHOD_PIN, $event->handover_method);
        $this->assertSame($this->guardianA->id, $event->verified_guardian_id);
        $this->assertSame(0, $this->guardianA->fresh()->failed_pin_attempts);

        $this->actingAs($this->attendantA)->get(route('handover.index'))->assertOk()->assertSee('PIN of Gina');
    }

    public function test_a_note_alone_cannot_release_a_child(): void
    {
        $this->verify(['handover_note' => 'Trust me'])->assertSessionHasErrors('pin');
        $this->actingAs($this->dispatcherA)
            ->post(route('handover.verify', $this->event), ['handover_note' => 'Trust me'])
            ->assertForbidden();

        $this->assertSame(BoardingEvent::HANDOVER_PENDING, $this->event->fresh()->handover_status);
    }

    public function test_malformed_pin_is_a_validation_error_and_does_not_count(): void
    {
        foreach (['12', 'abcd', '123456'] as $bad) {
            $this->verify(['pin' => $bad])->assertSessionHasErrors('pin');
        }

        $this->assertSame(0, $this->guardianA->fresh()->failed_pin_attempts);
    }

    public function test_yesterdays_pin_and_an_unlinked_guardians_pin_are_wrong(): void
    {
        $stranger = $this->makeGuardian('Sam', 'sam@test.example');
        $yesterday = $this->pin($this->guardianA);
        $this->travel(1)->days();

        // Skip the rare case where the old or foreign value happens to equal today's PIN.
        $today = $this->pin($this->guardianA);
        $wrong = array_values(array_filter([$yesterday, $this->pin($stranger)], fn ($p) => $p !== $today));
        $this->assertNotEmpty($wrong);

        foreach ($wrong as $pin) {
            $this->verify(['pin' => $pin])->assertSessionHasErrors('pin');
        }

        $this->assertSame(count($wrong), $this->guardianA->fresh()->failed_pin_attempts);
        $this->assertSame(BoardingEvent::HANDOVER_PENDING, $this->event->fresh()->handover_status);
    }

    public function test_three_wrong_pins_lock_handover_and_alert_the_dispatcher(): void
    {
        $sibling = Student::create([
            'provider_id' => $this->providerA->id, 'route_id' => $this->studentA->route_id, 'stop_id' => $this->studentA->stop_id,
            'name' => 'Sara Ahmed', 'grade' => '2', 'status' => Student::STATUS_ACTIVE,
        ]);
        $this->guardianA->students()->attach($sibling);
        $siblingEvent = $this->board($sibling);
        $pickup = $this->approvedPickup($this->studentA);
        $wrong = $this->wrongPin($this->guardianA);

        $this->verify(['pin' => $wrong])->assertSessionHasErrors('pin');
        $this->verify(['pin' => $wrong])->assertSessionHasErrors('pin');
        $this->assertFalse($this->guardianA->fresh()->pin_locked);
        $this->assertSame(0, Alert::count());

        $this->verify(['pin' => $wrong])->assertSessionHasErrors('pin');
        $this->assertNull(session()->getOldInput('pin'));

        $guardian = $this->guardianA->fresh();
        $this->assertTrue($guardian->pin_locked);
        $this->assertSame(3, $guardian->failed_pin_attempts);

        $alert = Alert::sole();
        $this->assertSame(Alert::TYPE_PIN_LOCK, $alert->type);
        $this->assertSame(Alert::SEVERITY_CRITICAL, $alert->severity);
        $this->assertSame($this->event->id, $alert->boarding_event_id);
        $this->assertStringContainsString('Arif Ahmed', $alert->message);
        $this->assertTrue(Notification::where('user_id', $this->dispatcherA->id)->where('type', 'handover_locked')->exists());
        $this->assertFalse(Notification::where('user_id', $this->dispatcherB->id)->exists());

        // Locked: the right PIN, an approved pickup person and a sibling are all refused, with no new alert.
        $this->verify(['pin' => $this->pin($this->guardianA)])->assertSessionHasErrors('handover');
        $this->verify(['authorized_pickup_id' => $pickup->id])->assertSessionHasErrors('handover');
        $this->verify(['pin' => $this->pin($this->guardianA)], $siblingEvent)->assertSessionHasErrors('handover');
        $this->assertSame(BoardingEvent::HANDOVER_PENDING, $this->event->fresh()->handover_status);
        $this->assertSame(BoardingEvent::HANDOVER_PENDING, $siblingEvent->fresh()->handover_status);
        $this->assertSame(1, Alert::count());

        $this->actingAs($this->dispatcherA)->get(route('handover.index'))->assertSee('Locked handovers')->assertSee('Arif Ahmed');
        $this->actingAs($this->dispatcherA)->get(route('alerts.index'))->assertSee('Handover locked');
        $this->actingAs($this->guardianA->user)->get(route('handover.pin'))->assertSee('Handover is locked');
    }

    public function test_only_the_providers_dispatcher_can_clear_the_lock(): void
    {
        $wrong = $this->wrongPin($this->guardianA);
        foreach (range(1, 3) as $try) {
            $this->verify(['pin' => $wrong]);
        }

        $unlock = route('handover.unlock', $this->studentA);
        $this->actingAs($this->attendantA)->post($unlock)->assertForbidden();
        $this->actingAs($this->guardianA->user)->post($unlock)->assertForbidden();
        $this->actingAs($this->dispatcherB)->post($unlock)->assertNotFound();
        $this->assertTrue($this->guardianA->fresh()->pin_locked);

        $this->actingAs($this->dispatcherA)->post($unlock, ['reason' => 'Parent confirmed by phone'])->assertSessionHas('status');

        $guardian = $this->guardianA->fresh();
        $this->assertFalse($guardian->pin_locked);
        $this->assertSame(0, $guardian->failed_pin_attempts);
        $this->assertSame(Alert::STATUS_RESOLVED, Alert::sole()->status);

        $this->actingAs($this->dispatcherA)->post($unlock, ['reason' => 'Again'])->assertSessionHasErrors('handover');

        $this->verify(['pin' => $this->pin($this->guardianA)])->assertSessionHasNoErrors();
        $this->assertSame(BoardingEvent::HANDOVER_VERIFIED, $this->event->fresh()->handover_status);
    }

    public function test_a_dispatcher_note_alone_never_releases_an_unattended_child_even_while_locked(): void
    {
        $this->actingAs($this->attendantA)->post(route('handover.unattended', $this->event));
        $wrong = $this->wrongPin($this->guardianA);
        foreach (range(1, 3) as $try) {
            $this->verify(['pin' => $wrong]);
        }
        $pickup = $this->approvedPickup($this->studentA);
        $post = fn (array $data) => $this->actingAs($this->dispatcherA)->post(route('handover.verify', $this->event), $data);

        $post(['handover_note' => 'ID checked at office'])->assertSessionHasErrors('pin');
        $post(['handover_note' => 'ID checked at office', 'school_drop' => '1'])->assertSessionHasErrors('handover');
        $post(['authorized_pickup_id' => $pickup->id])->assertSessionHasErrors('handover');
        $this->actingAs($this->dispatcherA)->post(route('handover.note', $this->event), ['case_note' => 'ID checked at office'])
            ->assertSessionHas('status');

        $event = $this->event->fresh();
        $this->assertTrue($event->isUnattendedOpen());
        $this->assertNull($event->handover_recorded_by);
        $this->assertNull($event->handover_method);
        $this->assertSame(0, Notification::where('type', 'handover_completed')->count());
        $this->actingAs($this->dispatcherA)->post(route('trips.complete', $this->tripA))->assertSessionHasErrors('trip');
        $this->assertSame(Trip::STATUS_IN_PROGRESS, $this->tripA->fresh()->status);

        // The legitimate way out: an audited lock reset, then an approved pickup person.
        $this->actingAs($this->dispatcherA)->post(route('handover.unlock', $this->studentA), ['reason' => 'Parent confirmed by phone']);
        $post(['authorized_pickup_id' => $pickup->id])->assertSessionHasNoErrors();
        $this->assertSame(BoardingEvent::METHOD_PICKUP, $this->event->fresh()->handover_method);
    }

    public function test_dispatcher_case_notes_are_recorded_with_author_and_time_and_change_nothing(): void
    {
        $url = route('handover.note', $this->event);
        $this->actingAs($this->dispatcherA)->post($url, ['case_note' => 'x'])->assertSessionHasErrors('handover');

        $this->actingAs($this->attendantA)->post(route('handover.unattended', $this->event));
        $sent = Notification::count();

        $this->actingAs($this->attendantA)->post($url, ['case_note' => 'x'])->assertForbidden();
        $this->actingAs($this->guardianA->user)->post($url, ['case_note' => 'x'])->assertForbidden();
        $this->actingAs($this->dispatcherB)->post($url, ['case_note' => 'x'])->assertNotFound();
        foreach (['', '   ', str_repeat('x', 501)] as $bad) {
            $this->actingAs($this->dispatcherA)->post($url, ['case_note' => $bad])->assertSessionHasErrors('case_note');
        }
        $this->actingAs($this->dispatcherA)->post($url, ['case_note' => 'Called the mother, on her way'])->assertSessionHas('status');

        $note = HandoverCaseNote::sole();
        $this->assertSame([$this->event->id, $this->dispatcherA->id, 'Called the mother, on her way'], [$note->boarding_event_id, $note->user_id, $note->note]);
        $this->assertNotNull($note->created_at);
        $this->assertSame($sent, Notification::count());
        $this->assertTrue($this->event->fresh()->isUnattendedOpen());
        $this->actingAs($this->dispatcherA)->get(route('handover.index'))->assertSee('Called the mother, on her way');
        $this->actingAs($this->attendantA)->get(route('handover.index'))->assertDontSee('Called the mother, on her way');

        $migration = require database_path('migrations/2026_12_31_000003_create_handover_case_notes_table.php');
        $migration->down();
        $migration->up();
    }

    public function test_the_unattended_alert_can_be_acknowledged_but_not_resolved_while_the_child_is_unaccounted(): void
    {
        $this->actingAs($this->attendantA)->post(route('handover.unattended', $this->event));
        $alert = Alert::sole();

        $this->actingAs($this->dispatcherA)->post(route('alerts.acknowledge', $alert))->assertSessionHas('status');
        $this->actingAs($this->dispatcherA)->post(route('alerts.resolve', $alert))->assertSessionHasErrors('alert');
        $this->assertSame(Alert::STATUS_ACKNOWLEDGED, $alert->fresh()->status);
        $this->actingAs($this->dispatcherA)->get(route('alerts.index'))->assertDontSee(route('alerts.resolve', $alert));

        $this->verify(['pin' => $this->pin($this->guardianA)])->assertSessionHasNoErrors();
        $this->assertSame(Alert::STATUS_RESOLVED, $alert->fresh()->status);
    }

    public function test_guardians_are_told_once_of_a_lock_and_once_of_its_clearance(): void
    {
        $told = fn (string $type) => Notification::where('type', $type)->where('user_id', $this->guardianA->user_id)->count();
        $wrong = $this->wrongPin($this->guardianA);
        foreach (range(1, 5) as $try) {
            $this->verify(['pin' => $wrong]);
        }
        $this->assertSame(1, $told('handover_locked'));

        foreach (range(1, 2) as $try) {
            $this->actingAs($this->dispatcherA)->post(route('handover.unlock', $this->studentA), ['reason' => 'Parent confirmed by phone']);
        }
        $this->assertSame(1, $told('handover_unlocked'));
    }

    // Daily PIN lifecycle

    public function test_wrong_pin_attempts_count_per_calendar_day_in_dhaka(): void
    {
        $this->assertSame('Asia/Dhaka', config('app.timezone'));
        // Both moments are the same UTC date: only the Dhaka date changes between them.
        $this->travelTo(Carbon::parse('2026-12-28 23:58', 'Asia/Dhaka'));
        foreach (range(1, 2) as $try) {
            $this->verify(['pin' => $this->wrongPin($this->guardianA)]);
        }

        $this->travelTo(Carbon::parse('2026-12-29 00:02', 'Asia/Dhaka'));
        $this->verify(['pin' => $this->wrongPin($this->guardianA)])->assertSessionHasErrors(['pin' => 'Wrong PIN. 2 tries left.']);
        $this->assertSame(1, $this->guardianA->fresh()->failed_pin_attempts);
        $this->assertFalse($this->guardianA->fresh()->pin_locked);

        foreach (range(1, 2) as $try) {
            $this->verify(['pin' => $this->wrongPin($this->guardianA)]);
        }
        $this->assertTrue($this->guardianA->fresh()->pin_locked);
        $this->assertSame(1, Alert::where('type', Alert::TYPE_PIN_LOCK)->count());

        $migration = require database_path('migrations/2026_12_31_000002_add_pin_attempts_on_to_guardians_table.php');
        $migration->down();
        $migration->up();
    }

    public function test_a_lock_and_an_open_unattended_case_survive_the_date_change(): void
    {
        $this->actingAs($this->attendantA)->post(route('handover.unattended', $this->event));
        foreach (range(1, 3) as $try) {
            $this->verify(['pin' => $this->wrongPin($this->guardianA)]);
        }
        $pickup = $this->approvedPickup($this->studentA);

        $this->travel(2)->days();

        $this->verify(['pin' => $this->pin($this->guardianA)])->assertSessionHasErrors('handover');
        $this->verify(['authorized_pickup_id' => $pickup->id])->assertSessionHasErrors('handover');
        $this->assertTrue($this->guardianA->fresh()->pin_locked);
        $this->assertTrue($this->event->fresh()->isUnattendedOpen());
        $this->actingAs($this->dispatcherA)->get(route('handover.index'))->assertSee('Locked handovers')->assertSee('Case open');
    }

    // Audit trail

    public function test_staff_who_marked_released_or_noted_a_child_cannot_be_deleted(): void
    {
        $other = $this->makeUser($this->providerA, User::ROLE_DISPATCHER, 'Dee', 'dispatch-2@test.example');
        $releaser = $this->makeUser($this->providerA, User::ROLE_DISPATCHER, 'Rex', 'dispatch-3@test.example');
        $noter = $this->makeUser($this->providerA, User::ROLE_DISPATCHER, 'Nina', 'dispatch-4@test.example');
        $spare = $this->makeUser($this->providerA, User::ROLE_ATTENDANT, 'Rita', 'rita@test.example');

        $this->actingAs($this->attendantA)->post(route('handover.unattended', $this->event));
        $this->actingAs($noter)->post(route('handover.note', $this->event), ['case_note' => 'Phoned home']);
        $this->actingAs($releaser)->post(route('handover.verify', $this->event), ['authorized_pickup_id' => $this->approvedPickup($this->studentA)->id])
            ->assertSessionHasNoErrors();
        // Off the trip, so only the child's own record still names the attendant.
        $this->tripA->update(['attendant_id' => $spare->id]);

        foreach ([$this->attendantA, $releaser, $noter] as $member) {
            $this->actingAs($other)->delete(route('staff.destroy', $member))->assertSessionHasErrors('staff');
            $this->assertNotNull($member->fresh(), $member->name);
        }
    }

    public function test_pin_is_refused_when_the_child_has_no_linked_guardian(): void
    {
        $this->guardianA->students()->detach();

        $this->verify(['pin' => '1234'])->assertSessionHasErrors('handover');
        $this->assertSame(BoardingEvent::HANDOVER_PENDING, $this->event->fresh()->handover_status);
    }

    public function test_only_the_assigned_attendant_carrying_the_child_sees_the_pickup_photo(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('pickups/test.png', 'image-bytes');
        $pickup = $this->approvedPickup($this->studentA);
        $url = route('pickups.photo', $pickup);
        $img = 'src="'.$url.'"';

        $this->actingAs($this->attendantA)->get($url)->assertOk();
        $this->actingAs($this->attendantA)->get(route('handover.index'))->assertSee($img, false);
        // Dispatch gets the pickup choices only when no attendant can release.
        $this->tripA->update(['attendant_id' => null]);
        $this->actingAs($this->dispatcherA)->get(route('handover.index'))->assertSee('Kamal Uncle')->assertDontSee($img, false);
        $this->tripA->update(['attendant_id' => $this->attendantA->id]);
        $this->actingAs($this->dispatcherA)->get($url)->assertForbidden();

        $colleague = $this->makeUser($this->providerA, User::ROLE_ATTENDANT, 'Al', 'attendant-2@test.example');
        $foreign = $this->makeUser($this->dispatcherB->provider, User::ROLE_ATTENDANT, 'Fay', 'attendant-b@test.example');
        foreach ([$colleague, $foreign] as $user) {
            $this->actingAs($user)->get($url)->assertNotFound();
        }

        $pickup->update(['approval_status' => AuthorizedPickup::STATUS_PENDING]);
        $this->actingAs($this->attendantA)->get($url)->assertNotFound();
        $pickup->update(['approval_status' => AuthorizedPickup::STATUS_APPROVED]);

        foreach ([Trip::STATUS_SCHEDULED, Trip::STATUS_COMPLETED] as $status) {
            $this->tripA->update(['status' => $status]);
            $this->actingAs($this->attendantA)->get($url)->assertNotFound();
        }
        $this->tripA->update(['status' => Trip::STATUS_IN_PROGRESS]);

        $this->event->update(['boarding_status' => BoardingEvent::BOARDING_ABSENT]);
        $this->actingAs($this->attendantA)->get($url)->assertNotFound();
        $this->event->update(['boarding_status' => BoardingEvent::BOARDING_BOARDED, 'dropped_off_at' => now()]);
        $this->actingAs($this->attendantA)->get($url)->assertNotFound();
    }

    public function test_guardians_see_only_delay_alerts_on_the_trip_page(): void
    {
        $alerts = [
            Alert::TYPE_DELAY => 'Van running late',
            Alert::TYPE_PIN_LOCK => 'Locked for Other Child',
            Alert::TYPE_UNATTENDED_DROP => 'Nobody for Other Child',
        ];
        foreach ($alerts as $type => $message) {
            Alert::create([
                'provider_id' => $this->providerA->id, 'trip_id' => $this->tripA->id, 'type' => $type,
                'severity' => Alert::SEVERITY_CRITICAL, 'status' => Alert::STATUS_OPEN, 'message' => $message,
            ]);
        }

        $this->actingAs($this->guardianA->user)->get(route('trips.show', $this->tripA))
            ->assertOk()->assertSee('Van running late')->assertDontSee('Other Child');
        $this->actingAs($this->dispatcherA)->get(route('trips.show', $this->tripA))
            ->assertSee('Locked for Other Child')->assertSee('Nobody for Other Child');
    }

    public function test_a_school_drop_off_is_refused_until_every_stop_is_reached(): void
    {
        $this->tripA->update(['shift' => Trip::SHIFT_MORNING]);
        $stop = \App\Models\Stop::create(['provider_id' => $this->providerA->id, 'name' => 'School gate', 'latitude' => 23.8, 'longitude' => 90.4]);
        $this->tripA->tripStops()->create(['stop_id' => $stop->id, 'stop_order' => 99, 'scheduled_time' => '08:00']);

        $this->verify(['school_drop' => '1', 'handover_note' => 'Received by class teacher'])->assertSessionHasErrors('handover');
        $this->assertSame(BoardingEvent::HANDOVER_PENDING, $this->event->fresh()->handover_status);
        $this->actingAs($this->attendantA)->get(route('handover.index'))->assertDontSee('name="school_drop"', false);
    }

    public function test_assigned_attendant_records_a_school_drop_off_on_a_morning_trip(): void
    {
        $this->tripA->update(['shift' => Trip::SHIFT_MORNING]);
        $this->actingAs($this->attendantA)->get(route('handover.index'))->assertSee('name="school_drop"', false);
        $this->actingAs($this->dispatcherA)->get(route('handover.index'))->assertDontSee('name="school_drop"', false);

        // A note on the ordinary button is still not enough, and the school button needs a note.
        $this->verify(['handover_note' => 'At the gate'])->assertSessionHasErrors('pin');
        $this->verify(['school_drop' => '1'])->assertSessionHasErrors('handover_note');

        $data = ['school_drop' => '1', 'handover_note' => 'Received by class teacher'];
        $this->actingAs($this->dispatcherA)->post(route('handover.verify', $this->event), $data)->assertForbidden();
        // Standing in for a missing attendant still does not let dispatch record a school drop-off.
        $this->tripA->update(['attendant_id' => null]);
        $this->actingAs($this->dispatcherA)->post(route('handover.verify', $this->event), $data)
            ->assertSessionHasErrors('handover');
        $this->tripA->update(['attendant_id' => $this->attendantA->id]);
        $colleague = $this->makeUser($this->providerA, User::ROLE_ATTENDANT, 'Al', 'attendant-2@test.example');
        $this->actingAs($colleague)->post(route('handover.verify', $this->event), $data)->assertForbidden();
        $this->actingAs($this->dispatcherB)->post(route('handover.verify', $this->event), $data)->assertNotFound();
        $this->assertSame(BoardingEvent::HANDOVER_PENDING, $this->event->fresh()->handover_status);

        $this->verify($data)->assertSessionHasNoErrors()->assertSessionHas('status');

        $event = $this->event->fresh();
        $this->assertSame(BoardingEvent::HANDOVER_VERIFIED, $event->handover_status);
        $this->assertSame(BoardingEvent::METHOD_SCHOOL, $event->handover_method);
        $this->assertSame('Received by class teacher', $event->handover_note);
        $this->assertNull($event->verified_guardian_id);
        $this->actingAs($this->attendantA)->get(route('handover.index'))->assertSee('School drop-off · Received by class teacher');
    }

    public function test_school_drop_off_is_refused_on_an_afternoon_trip_and_while_locked(): void
    {
        $data = ['school_drop' => '1', 'handover_note' => 'At the gate'];

        $this->actingAs($this->attendantA)->get(route('handover.index'))->assertDontSee('name="school_drop"', false);
        $this->verify($data)->assertSessionHasErrors('handover');

        $this->tripA->update(['shift' => Trip::SHIFT_MORNING]);
        $this->guardianA->update(['failed_pin_attempts' => 3, 'pin_locked' => true]);
        $this->verify($data)->assertSessionHasErrors('handover');

        $this->assertSame(BoardingEvent::HANDOVER_PENDING, $this->event->fresh()->handover_status);
    }

    // School drop-off (owner-approved interpretation)

    public function test_school_drop_off_needs_a_boarded_child_on_a_running_trip_and_records_who_and_when(): void
    {
        $this->tripA->update(['shift' => Trip::SHIFT_MORNING]);
        $data = ['school_drop' => '1', 'handover_note' => 'Received by class teacher'];

        $this->event->update(['boarding_status' => BoardingEvent::BOARDING_ABSENT]);
        $this->verify($data)->assertSessionHasErrors('handover');
        $this->event->update(['boarding_status' => BoardingEvent::BOARDING_BOARDED]);

        foreach ([Trip::STATUS_SCHEDULED, Trip::STATUS_COMPLETED] as $status) {
            $this->tripA->update(['status' => $status]);
            $this->verify($data)->assertSessionHasErrors('handover');
        }
        $this->tripA->update(['status' => Trip::STATUS_IN_PROGRESS]);

        $this->verify($data)->assertSessionHasNoErrors();

        $event = $this->event->fresh();
        $this->assertSame($this->attendantA->id, $event->handover_recorded_by);
        $this->assertSame(now()->toDateTimeString(), $event->dropped_off_at->toDateTimeString());
    }

    // Missing attendant

    public function test_a_trip_cannot_start_without_a_working_attendant(): void
    {
        config(['transport.require_checklist' => false]);
        $this->tripA->update(['status' => Trip::STATUS_SCHEDULED, 'started_at' => null]);
        $this->attendantA->update(['is_active' => false]);

        $this->actingAs($this->dispatcherA)->post(route('trips.start', $this->tripA))->assertSessionHasErrors('trip');
        $this->assertSame(Trip::STATUS_SCHEDULED, $this->tripA->fresh()->status);

        $this->attendantA->update(['is_active' => true]);
        $this->actingAs($this->dispatcherA)->post(route('trips.start', $this->tripA))->assertSessionHasNoErrors();
        $this->assertSame(Trip::STATUS_IN_PROGRESS, $this->tripA->fresh()->status);
    }

    public function test_dispatch_assigns_a_replacement_attendant_without_releasing_anyone(): void
    {
        $this->tripA->update(['shift' => Trip::SHIFT_MORNING]);
        $url = route('trips.attendant', $this->tripA);
        $spare = $this->makeUser($this->providerA, User::ROLE_ATTENDANT, 'Rita', 'rita@test.example');

        // Only while the trip has no working attendant.
        $this->actingAs($this->dispatcherA)->get(route('trips.show', $this->tripA))->assertDontSee($url);
        $this->actingAs($this->dispatcherA)->post($url, ['attendant_id' => $spare->id])->assertSessionHasErrors('attendant_id');

        $this->tripA->update(['attendant_id' => null]);
        $this->actingAs($this->dispatcherA)->get(route('trips.show', $this->tripA))->assertSee($url)->assertSee('Rita');

        foreach ([$this->attendantA, $this->guardianA->user] as $user) {
            $this->actingAs($user)->post($url, ['attendant_id' => $spare->id])->assertForbidden();
        }
        $this->actingAs($this->dispatcherB)->post($url, ['attendant_id' => $spare->id])->assertNotFound();

        $foreign = $this->makeUser($this->dispatcherB->provider, User::ROLE_ATTENDANT, 'Fay', 'attendant-b@test.example');
        $inactive = $this->makeUser($this->providerA, User::ROLE_ATTENDANT, 'Ina', 'ina@test.example');
        $inactive->update(['is_active' => false]);
        $busy = $this->makeUser($this->providerA, User::ROLE_ATTENDANT, 'Bea', 'bea@test.example');
        $otherRoute = Route::create(['provider_id' => $this->providerA->id, 'name' => 'Gulshan Line', 'monthly_fee' => 3000, 'is_active' => true]);
        Trip::create($this->tripA->only(['provider_id', 'vehicle_id', 'driver_id', 'trip_date', 'shift']) + [
            'route_id' => $otherRoute->id, 'attendant_id' => $busy->id, 'status' => Trip::STATUS_SCHEDULED,
        ]);

        foreach ([$foreign, $inactive, $busy, $this->dispatcherA] as $user) {
            $this->actingAs($this->dispatcherA)->post($url, ['attendant_id' => $user->id])->assertSessionHasErrors('attendant_id');
        }
        $this->assertNull($this->tripA->fresh()->attendant_id);

        $this->actingAs($this->dispatcherA)->post($url, ['attendant_id' => $spare->id, 'reason' => str_repeat('x', 201)])
            ->assertSessionHasErrors('reason');
        $this->assertSame(0, HandoverCaseNote::count());

        $this->actingAs($this->dispatcherA)->post($url, ['attendant_id' => $spare->id, 'reason' => 'Amy is ill'])->assertSessionHas('status');

        $note = HandoverCaseNote::sole();
        $this->assertSame(
            [$this->tripA->id, $this->dispatcherA->id, 'Replacement attendant assigned: Rita. Reason: Amy is ill'],
            [$note->trip_id, $note->user_id, $note->note],
        );
        $this->assertNotNull($note->created_at);
        $this->assertSame($spare->id, $this->tripA->fresh()->attendant_id);
        $this->assertSame(BoardingEvent::HANDOVER_PENDING, $this->event->fresh()->handover_status);
        $this->assertNull($this->event->fresh()->dropped_off_at);

        $this->actingAs($spare)->post(route('handover.verify', $this->event), ['school_drop' => '1', 'handover_note' => 'Class teacher'])
            ->assertSessionHasNoErrors();
    }

    public function test_dispatch_cannot_release_with_a_note_a_child_dispatch_itself_marked_unattended(): void
    {
        $this->tripA->update(['attendant_id' => null]);
        $this->actingAs($this->dispatcherA)->post(route('handover.unattended', $this->event))->assertSessionHas('status');

        $this->actingAs($this->dispatcherA)
            ->post(route('handover.verify', $this->event), ['handover_note' => 'At the gate'])
            ->assertSessionHasErrors('pin');
        $this->assertNull($this->event->fresh()->dropped_off_at);
    }

    public function test_a_replacement_attendant_releases_a_dispatch_marked_case_by_pickup(): void
    {
        $this->tripA->update(['attendant_id' => null]);
        $this->actingAs($this->dispatcherA)->post(route('handover.unattended', $this->event))->assertSessionHas('status');

        $spare = $this->makeUser($this->providerA, User::ROLE_ATTENDANT, 'Rita', 'rita@test.example');
        $this->actingAs($this->dispatcherA)->post(route('trips.attendant', $this->tripA), ['attendant_id' => $spare->id]);

        $this->actingAs($spare)->post(route('handover.unattended', $this->event))->assertSessionHasErrors('handover');
        $this->actingAs($spare)->post(route('handover.verify', $this->event), ['handover_note' => 'x'])->assertSessionHasErrors('pin');
        $this->actingAs($this->dispatcherA)->post(route('handover.verify', $this->event), ['handover_note' => 'x'])->assertSessionHasErrors('pin');
        $this->assertNull($this->event->fresh()->dropped_off_at);

        $this->actingAs($spare)
            ->post(route('handover.verify', $this->event), ['authorized_pickup_id' => $this->approvedPickup($this->studentA)->id])
            ->assertSessionHasNoErrors();
        $this->assertSame(BoardingEvent::METHOD_PICKUP, $this->event->fresh()->handover_method);
    }

    // Clearing a PIN lock

    public function test_clearing_a_lock_needs_a_reason_and_records_who_when_trip_and_child(): void
    {
        $wrong = $this->wrongPin($this->guardianA);
        foreach (range(1, 3) as $try) {
            $this->verify(['pin' => $wrong]);
        }
        $unlock = route('handover.unlock', $this->studentA);

        foreach ([[], ['reason' => '   '], ['reason' => str_repeat('x', 501)]] as $bad) {
            $this->actingAs($this->dispatcherA)->post($unlock, $bad)->assertSessionHasErrors('reason');
        }
        $this->assertTrue($this->guardianA->fresh()->pin_locked);
        $this->assertSame(0, PinLockClearance::count());

        $this->actingAs($this->dispatcherA)->post($unlock, ['reason' => 'Parent confirmed by phone', 'pin' => $wrong])
            ->assertSessionHas('status');

        $record = PinLockClearance::sole();
        $this->assertSame(
            [$this->providerA->id, $this->studentA->id, $this->tripA->id, $this->dispatcherA->id, 'Parent confirmed by phone'],
            [$record->provider_id, $record->student_id, $record->trip_id, $record->cleared_by, $record->reason],
        );
        $this->assertNotNull($record->created_at);
        $this->assertArrayNotHasKey('pin', $record->getAttributes());

        // The record must keep naming its author.
        $this->actingAs($this->dispatcherA)->delete(route('staff.destroy', $this->dispatcherA))->assertSessionHasErrors('staff');

        $migration = require database_path('migrations/2026_12_31_000001_create_pin_lock_clearances_table.php');
        $migration->down();
        $migration->up();
    }

    // Guardian notifications (F20)

    public function test_each_guardian_gets_exactly_one_notification_per_release(): void
    {
        $second = $this->makeGuardian('Omar', 'omar@test.example');
        $second->students()->attach($this->studentA);
        $told = fn () => Notification::where('type', 'handover_completed')->pluck('user_id')->sort()->values()->all();
        $both = collect([$this->guardianA->user_id, $second->user_id])->sort()->values()->all();

        $this->verify(['pin' => $this->wrongPin($this->guardianA)]);
        $this->assertSame([], $told());

        $this->verify(['pin' => $this->pin($this->guardianA)]);
        $this->assertSame($both, $told());

        $this->verify(['pin' => $this->pin($this->guardianA)])->assertSessionHasErrors('handover');
        $this->assertSame($both, $told());

        $this->tripA->update(['shift' => Trip::SHIFT_MORNING]);
        foreach (['pickup', 'school'] as $method) {
            Notification::query()->delete();
            $this->event->fresh()->update(['handover_status' => BoardingEvent::HANDOVER_PENDING, 'dropped_off_at' => null]);
            $this->verify($method === 'pickup'
                ? ['authorized_pickup_id' => $this->approvedPickup($this->studentA)->id]
                : ['school_drop' => '1', 'handover_note' => 'Class teacher'])->assertSessionHasNoErrors();
            $this->assertSame($both, $told(), $method);
        }
    }

    public function test_dispatch_cannot_release_a_pending_child_while_an_attendant_is_working(): void
    {
        $this->actingAs($this->dispatcherA)->get(route('handover.index'))
            ->assertOk()->assertSee('Arif Ahmed')->assertDontSee(route('handover.verify', $this->event));

        foreach ([['pin' => $this->pin($this->guardianA)], ['authorized_pickup_id' => $this->approvedPickup($this->studentA)->id]] as $data) {
            $this->actingAs($this->dispatcherA)->post(route('handover.verify', $this->event), $data)->assertForbidden();
        }
        $this->assertNull($this->event->fresh()->dropped_off_at);

        $this->tripA->update(['attendant_id' => null]);
        $this->actingAs($this->dispatcherA)->get(route('handover.index'))->assertSee(route('handover.verify', $this->event));
        $this->actingAs($this->dispatcherA)->post(route('handover.verify', $this->event), ['pin' => $this->pin($this->guardianA)])
            ->assertSessionHasNoErrors();
    }

    public function test_dispatch_can_release_an_open_unattended_case_while_an_attendant_is_working(): void
    {
        $this->actingAs($this->attendantA)->post(route('handover.unattended', $this->event))->assertSessionHas('status');

        $this->actingAs($this->dispatcherA)->post(route('handover.verify', $this->event), ['pin' => $this->pin($this->guardianA)])
            ->assertSessionHasNoErrors();
        $this->assertSame(BoardingEvent::HANDOVER_VERIFIED, $this->event->fresh()->handover_status);
    }

    public function test_a_pin_and_a_pickup_person_together_are_rejected(): void
    {
        $this->verify(['pin' => $this->wrongPin($this->guardianA), 'authorized_pickup_id' => $this->approvedPickup($this->studentA)->id])
            ->assertSessionHasErrors('pin');

        $this->assertNull($this->event->fresh()->dropped_off_at);
        $this->assertSame(0, (int) $this->guardianA->fresh()->failed_pin_attempts);
    }

    public function test_a_pin_lock_alert_cannot_be_resolved_by_hand_while_the_lock_is_on(): void
    {
        foreach (range(1, 3) as $try) {
            $this->verify(['pin' => $this->wrongPin($this->guardianA)]);
        }
        $alert = Alert::where('type', Alert::TYPE_PIN_LOCK)->sole();

        $this->actingAs($this->dispatcherA)->get(route('alerts.index'))->assertDontSee(route('alerts.resolve', $alert));
        $this->actingAs($this->dispatcherA)->post(route('alerts.resolve', $alert))->assertSessionHasErrors('alert');
        $this->assertSame(Alert::STATUS_OPEN, $alert->fresh()->status);

        // With the lock off the alert is an ordinary one again.
        $this->guardianA->update(['pin_locked' => false]);
        $this->actingAs($this->dispatcherA)->post(route('alerts.resolve', $alert))->assertSessionHasNoErrors();
        $this->assertSame(Alert::STATUS_RESOLVED, $alert->fresh()->status);
    }

    private function verify(array $data, ?BoardingEvent $event = null)
    {

        return $this->actingAs($this->attendantA)->post(route('handover.verify', $event ?? $this->event), $data);
    }

    private function pin(Guardian $guardian): string
    {
        return app(HandoverService::class)->pinFor($guardian);
    }

    private function wrongPin(Guardian $guardian): string
    {
        return str_pad((string) (((int) $this->pin($guardian) + 1) % 10000), 4, '0', STR_PAD_LEFT);
    }

    private function board(Student $student): BoardingEvent
    {
        return BoardingEvent::create([
            'trip_id' => $this->tripA->id,
            'student_id' => $student->id,
            'stop_id' => $student->stop_id,
            'attendant_id' => $this->attendantA->id,
            'boarding_status' => BoardingEvent::BOARDING_BOARDED,
            'handover_status' => BoardingEvent::HANDOVER_PENDING,
            'boarded_at' => now(),
        ]);
    }

    private function approvedPickup(Student $student): AuthorizedPickup
    {
        return AuthorizedPickup::create([
            'guardian_id' => $this->guardianA->id,
            'student_id' => $student->id,
            'name' => 'Kamal Uncle',
            'relation' => 'Uncle',
            'phone' => '01711112222',
            'photo_path' => 'pickups/test.png',
            'approval_status' => AuthorizedPickup::STATUS_APPROVED,
        ]);
    }

    private function makeGuardian(string $name, string $email): Guardian
    {
        $user = $this->makeUser($this->providerA, User::ROLE_GUARDIAN, $name, $email);

        return Guardian::create(['user_id' => $user->id, 'provider_id' => $this->providerA->id]);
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
