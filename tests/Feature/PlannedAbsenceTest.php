<?php

namespace Tests\Feature;

use App\Models\AbsenceRequest;
use App\Models\Student;
use App\Models\Trip;
use App\Models\User;
use App\Services\TripService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** SRS F12: planned absence requests. */
class PlannedAbsenceTest extends TestCase
{
    use RefreshDatabase;

    private User $guardian;

    private Student $child;

    protected function setUp(): void
    {
        parent::setUp();

        $this->at('2026-11-16 05:00:00'); // a Monday, before the 6:00 cut-off
        $this->seed();
        $this->guardian = $this->user('guardian@example.com');
        $this->child = $this->guardian->guardian->students()->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_a_guardian_reports_a_date_range(): void
    {
        $this->report('2026-11-16', '2026-11-18')->assertRedirect(route('absences.index'))->assertSessionHas('status');

        $absence = AbsenceRequest::sole();
        $this->assertSame($this->child->id, $absence->student_id);
        $this->assertSame(1, AbsenceRequest::query()->effectiveOn(Carbon::parse('2026-11-18'))->count());
        $this->assertSame(0, AbsenceRequest::query()->effectiveOn(Carbon::parse('2026-11-19'))->count());

        $this->actingAs($this->guardian)->get(route('absences.index'))->assertOk()->assertSee($this->child->name);
        $this->actingAs($this->user('dispatcher@example.com'))->get(route('absences.index'))
            ->assertOk()->assertSee($this->child->name)->assertDontSee('name="start_date"', false);
    }

    public function test_today_is_refused_after_the_cut_off_but_tomorrow_is_not(): void
    {
        $this->at('2026-11-16 06:00:00');

        $this->report('2026-11-16', '2026-11-16')->assertSessionHasErrors('start_date');
        $this->report('2026-11-17', '2026-11-17')->assertSessionHasNoErrors();

        $this->assertSame(1, AbsenceRequest::count());
    }

    public function test_bad_or_overlapping_dates_are_refused(): void
    {
        $this->report('2026-11-15', '2026-11-16')->assertSessionHasErrors('start_date');
        $this->report('2026-11-18', '2026-11-17')->assertSessionHasErrors('end_date');
        $this->report('2026-11-17', '2027-01-30')->assertSessionHasErrors('end_date');

        $this->report('2026-11-17', '2026-11-19')->assertSessionHasNoErrors();
        $this->report('2026-11-19', '2026-11-20')->assertSessionHasErrors('start_date');

        $this->assertSame(1, AbsenceRequest::count());
    }

    public function test_an_absence_can_be_cancelled_only_before_the_cut_off(): void
    {
        $this->report('2026-11-16', '2026-11-16');
        $this->report('2026-11-17', '2026-11-17');
        [$today, $tomorrow] = AbsenceRequest::orderBy('start_date')->get()->all();
        $this->at('2026-11-16 07:00:00');

        $this->actingAs($this->guardian)->post(route('absences.cancel', $today))->assertSessionHasErrors('absence');
        $this->actingAs($this->guardian)->post(route('absences.cancel', $tomorrow))->assertSessionHas('status');

        $this->assertSame(AbsenceRequest::STATUS_ACTIVE, $today->fresh()->status);
        $this->assertSame(AbsenceRequest::STATUS_CANCELLED, $tomorrow->fresh()->status);
    }

    public function test_only_the_childs_guardian_can_report_or_cancel(): void
    {
        $this->report('2026-11-17', '2026-11-17');
        $absence = AbsenceRequest::sole();

        foreach (['dispatcher@example.com', 'admin@example.com', 'driver@example.com', 'attendant@example.com'] as $email) {
            $this->actingAs($this->user($email))->post(route('absences.cancel', $absence))->assertForbidden();
        }

        $this->guardian->guardian->students()->detach();
        $this->report('2026-11-20', '2026-11-20')->assertNotFound();
        $this->actingAs($this->guardian->fresh())->post(route('absences.cancel', $absence))->assertNotFound();

        $this->assertSame(AbsenceRequest::STATUS_ACTIVE, $absence->fresh()->status);
    }

    public function test_the_attendants_list_shows_the_planned_absence(): void
    {
        $attendant = $this->user('attendant@example.com');
        app(TripService::class)->generateDailyTrips($attendant->provider_id, today());
        Trip::where('attendant_id', $attendant->id)->where('route_id', $this->child->route_id)
            ->where('shift', 'morning')->firstOrFail()
            ->update(['status' => Trip::STATUS_IN_PROGRESS, 'started_at' => now()]);

        $this->actingAs($attendant)->get(route('boarding.index'))->assertSee($this->child->name)->assertDontSee('Planned absence');

        $this->report('2026-11-16', '2026-11-16');

        $this->actingAs($attendant)->get(route('boarding.index'))->assertSee('Planned absence');
    }

    private function report(string $from, string $to)
    {
        return $this->actingAs($this->guardian->fresh())->post(route('absences.store'), [
            'student_id' => $this->child->id, 'start_date' => $from, 'end_date' => $to,
        ]);
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time));
        CarbonImmutable::setTestNow(Carbon::now());
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }
}
