<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Notification;
use App\Models\Trip;
use App\Models\TripChecklist;
use App\Models\User;
use App\Services\TripService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PreTripChecklistTest extends TestCase
{
    use RefreshDatabase;

    private Trip $trip;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-16 05:00:00'));
        CarbonImmutable::setTestNow(Carbon::now());

        $this->seed();
        $driver = $this->user('driver@example.com');
        app(TripService::class)->generateDailyTrips($driver->provider_id, today());
        $this->trip = Trip::where('driver_id', $driver->id)->where('shift', 'morning')->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_driver_sees_the_five_items(): void
    {
        $response = $this->actingAs($this->user('driver@example.com'))
            ->get(route('trips.checklist.index', $this->trip))
            ->assertOk()
            ->assertSee('Submit checklist');

        foreach (TripChecklist::ITEMS as $label) {
            $response->assertSee($label);
        }
    }

    public function test_a_clean_checklist_passes_without_alerting_dispatch(): void
    {
        $this->submit()->assertRedirect(route('trips.checklist.index', $this->trip));

        $this->assertTrue($this->trip->checklist()->sole()->passed);
        $this->assertFalse(Alert::where('type', 'checklist')->exists());
        $this->assertFalse(Notification::where('type', 'checklist_failed')->exists());
    }

    public function test_a_failed_item_alerts_dispatch_once(): void
    {
        $this->submit(['brakes_ok' => 0]);
        $this->submit(['brakes_ok' => 0]);

        $this->assertFalse($this->trip->checklist()->sole()->passed);
        $alert = Alert::where('type', 'checklist')->sole();
        $this->assertStringContainsString('Brakes', $alert->message);
        $this->assertSame(1, Notification::where('type', 'checklist_failed')
            ->where('user_id', $this->user('dispatcher@example.com')->id)->count());

        $this->actingAs($this->user('dispatcher@example.com'))
            ->get(route('alerts.index'))
            ->assertOk()
            ->assertSee($alert->message);
    }

    public function test_the_checklist_can_be_resubmitted_after_a_repair(): void
    {
        $this->submit(['brakes_ok' => 0]);
        $this->submit();

        $this->assertTrue($this->trip->checklist()->sole()->passed);
    }

    public function test_every_item_must_be_answered(): void
    {
        $this->actingAs($this->user('driver@example.com'))
            ->post(route('trips.checklist.store', $this->trip), ['tyres_ok' => 1])
            ->assertSessionHasErrors(['brakes_ok', 'lights_ok', 'first_aid_ok', 'doors_ok']);

        $this->assertSame(0, TripChecklist::count());
    }

    public function test_only_the_trips_driver_can_submit(): void
    {
        foreach (['dispatcher@example.com', 'admin@example.com', 'attendant@example.com', 'guardian@example.com'] as $email) {
            $response = $this->actingAs($this->user($email))
                ->post(route('trips.checklist.store', $this->trip), $this->answers());

            $this->assertContains($response->status(), [403, 404], $email);
        }

        $this->assertSame(0, TripChecklist::count());
    }

    public function test_it_is_closed_once_the_trip_has_started(): void
    {
        $this->trip->update(['status' => Trip::STATUS_IN_PROGRESS]);

        $this->submit()->assertSessionHasErrors('checklist');

        $this->assertSame(0, TripChecklist::count());
    }

    public function test_the_trip_page_links_to_the_checklist_for_those_who_may_open_it(): void
    {
        $link = route('trips.checklist.index', $this->trip);

        foreach (['driver@example.com', 'dispatcher@example.com'] as $email) {
            $this->actingAs($this->user($email))->get(route('trips.show', $this->trip))->assertSee($link);
        }

        $this->actingAs($this->user('attendant@example.com'))->get(route('trips.show', $this->trip))->assertDontSee($link);
    }

    public function test_a_trip_cannot_start_until_the_checklist_passes(): void
    {
        $driver = $this->user('driver@example.com');

        $this->actingAs($driver)->post(route('trips.start', $this->trip))->assertSessionHasErrors('trip');
        $this->submit(['doors_ok' => 0]);
        $this->actingAs($driver)->post(route('trips.start', $this->trip))->assertSessionHasErrors('trip');
        $this->submit();
        $this->actingAs($driver)->post(route('trips.start', $this->trip));

        $this->assertSame(Trip::STATUS_IN_PROGRESS, $this->trip->fresh()->status);
    }

    /** @param  array<string, int>  $overrides */
    private function answers(array $overrides = []): array
    {
        return array_merge(array_fill_keys(array_keys(TripChecklist::ITEMS), 1), $overrides);
    }

    /** @param  array<string, int>  $overrides */
    private function submit(array $overrides = [])
    {
        return $this->actingAs($this->user('driver@example.com'))
            ->post(route('trips.checklist.store', $this->trip), $this->answers($overrides));
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }
}
