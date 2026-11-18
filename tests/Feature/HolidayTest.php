<?php

namespace Tests\Feature;

use App\Models\Holiday;
use App\Models\Provider;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Per-provider holiday calendar that F6 trip generation consults.
 * Synthetic data only; independent of the demo seeder.
 */
class HolidayTest extends TestCase
{
    use RefreshDatabase;

    private Provider $alpha;
    private Provider $beta;
    private User $adminA;
    private User $dispatcherA;
    private User $adminB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alpha = Provider::create(['name' => 'Alpha Transport', 'type' => 'school', 'is_active' => true]);
        $this->beta = Provider::create(['name' => 'Beta Transport', 'type' => 'school', 'is_active' => true]);

        $this->adminA = $this->makeUser($this->alpha, User::ROLE_ADMIN, 'admin-a@test.example');
        $this->dispatcherA = $this->makeUser($this->alpha, User::ROLE_DISPATCHER, 'dispatch-a@test.example');
        $this->adminB = $this->makeUser($this->beta, User::ROLE_ADMIN, 'admin-b@test.example');
    }

    public function test_an_admin_and_a_dispatcher_can_add_a_holiday_for_their_provider(): void
    {
        foreach ([[$this->adminA, '2026-12-16', 'Victory Day'], [$this->dispatcherA, '2026-12-25', 'Winter Break']] as [$user, $date, $name]) {
            $this->actingAs($user)
                ->post(route('holidays.store'), ['date' => $date, 'name' => $name])
                ->assertRedirect(route('holidays.index'));

            $this->assertDatabaseHas('holidays', ['provider_id' => $this->alpha->id, 'name' => $name]);
        }

        $this->assertSame(2, Holiday::where('provider_id', $this->alpha->id)->count());
        $this->assertSame(0, Holiday::where('provider_id', $this->beta->id)->count());
    }

    public function test_the_edges_of_the_accepted_year_range_are_allowed(): void
    {
        foreach (['2000-01-01', '2099-12-31'] as $date) {
            $this->actingAs($this->adminA)
                ->post(route('holidays.store'), ['date' => $date, 'name' => 'Edge'])
                ->assertSessionHasNoErrors();
        }

        $this->assertSame(2, Holiday::count());
    }

    public function test_the_provider_comes_from_the_signed_in_user_not_from_the_request(): void
    {
        $this->actingAs($this->adminA)
            ->post(route('holidays.store'), ['date' => '2026-12-16', 'name' => 'Victory Day', 'provider_id' => $this->beta->id])
            ->assertRedirect(route('holidays.index'));

        $this->assertSame($this->alpha->id, Holiday::sole()->provider_id);
    }

    public function test_the_list_shows_only_the_signed_in_providers_holidays(): void
    {
        $this->holiday($this->alpha, '2026-12-16', 'Alpha Day');
        $this->holiday($this->beta, '2026-12-17', 'Beta Day');

        $this->actingAs($this->adminA)->get(route('holidays.index'))
            ->assertOk()->assertSee('Alpha Day')->assertDontSee('Beta Day');

        $this->actingAs($this->adminB)->get(route('holidays.index'))
            ->assertOk()->assertSee('Beta Day')->assertDontSee('Alpha Day');
    }

    public function test_holiday_names_are_escaped_when_shown(): void
    {
        $this->holiday($this->alpha, '2026-12-16', '<script>alert(1)</script>');

        $this->actingAs($this->adminA)->get(route('holidays.index'))
            ->assertOk()->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
    }

    public function test_control_characters_in_a_name_are_rejected(): void
    {
        $bad = [
            "Line\nBreak", "Tab\tName", "Bell\x07Name", "Nul\0Name", "Carriage\rReturn",
            "Del\x7FName", "C1\u{0085}Name", "Sep\u{2028}Name", "Para\u{2029}Name", "Bad\xFFUtf8",
        ];

        foreach ($bad as $name) {
            $this->actingAs($this->adminA)
                ->post(route('holidays.store'), ['date' => '2026-12-16', 'name' => $name])
                ->assertSessionHasErrors(['name' => 'The name must not contain line breaks or other control or invisible separator characters.']);
        }

        $this->assertSame(0, Holiday::count());
    }

    public function test_the_name_rule_itself_does_not_rely_on_input_trimming(): void
    {
        // TrimStrings would strip a trailing newline before the rule runs; with it off, the controller's own
        // rule must still refuse the name (a `$` anchor would let "ab\n" through).
        $this->withoutMiddleware(TrimStrings::class)
            ->actingAs($this->adminA)
            ->post(route('holidays.store'), ['date' => '2026-12-16', 'name' => "ab\n"])
            ->assertSessionHasErrors('name');

        $this->assertSame(0, Holiday::count());
    }

    public function test_ordinary_names_including_bengali_and_zero_width_joiners_are_accepted(): void
    {
        // U+200D / U+200C are format characters Bengali needs; only true control characters are refused.
        foreach (['Victory Day', 'বিজয় দিবস', "র\u{200D}্যালি দিবস", "Eid\u{200C} Break", "St. Mary's (Closed) – 2026"] as $i => $name) {
            $this->actingAs($this->adminA)
                ->post(route('holidays.store'), ['date' => sprintf('2026-12-%02d', 10 + $i), 'name' => $name])
                ->assertSessionHasNoErrors();
        }

        $this->assertSame(5, Holiday::count());
        $this->assertContains("র\u{200D}্যালি দিবস", Holiday::pluck('name')->all()); // the joiner survives storage
        $this->assertContains("Eid\u{200C} Break", Holiday::pluck('name')->all());
    }

    public function test_a_field_error_is_tied_to_its_input_for_assistive_technology(): void
    {
        $page = $this->actingAs($this->adminA)->from(route('holidays.index'))->followingRedirects()
            ->post(route('holidays.store'), ['date' => '2026-12-16', 'name' => "Bad\nName"]);

        $html = $page->assertOk()->getContent();

        // The attributes must sit on the NAME input itself, not merely appear somewhere on the page.
        $this->assertMatchesRegularExpression('/<input id="name"[^>]*aria-invalid="true"[^>]*aria-describedby="name-error"/s', $html);
        $this->assertMatchesRegularExpression('/<p id="name-error"[^>]*>[^<]*control/s', $html);
        $this->assertDoesNotMatchRegularExpression('/<input id="date"[^>]*aria-(invalid|describedby)/s', $html);
        $this->assertStringNotContainsString('date-error', $html); // the valid field is not flagged

        $this->holiday($this->alpha, '2026-12-17', 'Taken');
        $dupe = $this->actingAs($this->adminA)->from(route('holidays.index'))->followingRedirects()
            ->post(route('holidays.store'), ['date' => '2026-12-17', 'name' => 'Again']);

        $html = $dupe->getContent();
        $this->assertMatchesRegularExpression('/<input id="date"[^>]*aria-invalid="true"[^>]*aria-describedby="date-error"/s', $html);
        $this->assertMatchesRegularExpression('/<p id="date-error"[^>]*>\s*That date is already a holiday\./s', $html);
        $this->assertStringNotContainsString('name-error', $html);
    }

    public function test_a_clean_form_carries_no_error_markup(): void
    {
        $this->actingAs($this->adminA)->get(route('holidays.index'))
            ->assertOk()->assertDontSee('aria-invalid', false)->assertDontSee('-error"', false);
    }

    public function test_a_staff_account_with_no_provider_is_refused(): void
    {
        $orphan = User::create([
            'provider_id' => null, 'name' => 'No Provider', 'email' => 'orphan@test.example',
            'password' => 'password', 'role' => User::ROLE_ADMIN, 'is_active' => true,
        ]);

        $this->actingAs($orphan)->get(route('holidays.index'))->assertForbidden();
        $this->actingAs($orphan)->post(route('holidays.store'), ['date' => '2026-12-20', 'name' => 'X'])->assertForbidden();
        $this->assertSame(0, Holiday::count());
    }

    public function test_invalid_input_is_rejected(): void
    {
        $cases = [
            'missing date' => [['name' => 'X'], 'date'],
            'wrong format' => [['date' => '16/12/2026', 'name' => 'X'], 'date'],
            'impossible date' => [['date' => '2026-02-31', 'name' => 'X'], 'date'],
            'not a date' => [['date' => 'tomorrow', 'name' => 'X'], 'date'],
            'missing name' => [['date' => '2026-12-16'], 'name'],
            'blank name' => [['date' => '2026-12-16', 'name' => '   '], 'name'],
            'year too early' => [['date' => '0999-01-01', 'name' => 'X'], 'date'],
            'year too late' => [['date' => '2100-01-01', 'name' => 'X'], 'date'],
            'name too long' => [['date' => '2026-12-16', 'name' => str_repeat('a', 121)], 'name'],
        ];

        foreach ($cases as $label => [$payload, $field]) {
            $this->actingAs($this->adminA)->post(route('holidays.store'), $payload)->assertSessionHasErrors($field);
        }

        $this->assertSame(0, Holiday::count());
    }

    public function test_the_same_date_cannot_be_added_twice_for_one_provider(): void
    {
        $this->holiday($this->alpha, '2026-12-16', 'Victory Day');

        $this->actingAs($this->adminA)
            ->post(route('holidays.store'), ['date' => '2026-12-16', 'name' => 'Again'])
            ->assertSessionHasErrors('date');

        $this->assertSame(1, Holiday::where('provider_id', $this->alpha->id)->count());
    }

    public function test_two_providers_may_both_have_a_holiday_on_the_same_date(): void
    {
        $this->holiday($this->alpha, '2026-12-16', 'Alpha Day');

        $this->actingAs($this->adminB)
            ->post(route('holidays.store'), ['date' => '2026-12-16', 'name' => 'Beta Day'])
            ->assertRedirect(route('holidays.index'));

        $this->assertSame(2, Holiday::count());
    }

    public function test_the_database_refuses_a_duplicate_date_for_one_provider(): void
    {
        $this->holiday($this->alpha, '2026-12-16', 'Victory Day');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->holiday($this->alpha, '2026-12-16', 'Duplicate');
    }

    public function test_a_lost_race_on_the_same_date_is_reported_as_a_validation_error(): void
    {
        // The existence check passes, then a competing request inserts the same date first.
        $fired = false;
        Holiday::creating(function () use (&$fired) {
            if (! $fired) {
                $fired = true;
                // Through the model so SQLite stores the date in the same format as the request's insert.
                Holiday::withoutEvents(fn () => $this->holiday($this->alpha, '2026-12-16', 'Competitor'));
            }
        });

        try {
            $this->actingAs($this->adminA)
                ->post(route('holidays.store'), ['date' => '2026-12-16', 'name' => 'Mine'])
                ->assertSessionHasErrors('date');
        } finally {
            Holiday::flushEventListeners();
        }

        $this->assertSame(['Competitor'], Holiday::pluck('name')->all());
    }

    public function test_a_holiday_can_be_removed_by_its_own_provider_only(): void
    {
        $holiday = $this->holiday($this->alpha, '2026-12-16', 'Victory Day');

        $this->actingAs($this->adminB)->delete(route('holidays.destroy', $holiday))->assertNotFound();
        $this->assertDatabaseHas('holidays', ['id' => $holiday->id]);

        $this->actingAs($this->dispatcherA)->delete(route('holidays.destroy', $holiday))->assertRedirect(route('holidays.index'));
        $this->assertDatabaseMissing('holidays', ['id' => $holiday->id]);
    }

    public function test_only_the_office_roles_can_manage_holidays(): void
    {
        $holiday = $this->holiday($this->alpha, '2026-12-16', 'Victory Day');

        foreach ([User::ROLE_GUARDIAN, User::ROLE_DRIVER, User::ROLE_ATTENDANT] as $role) {
            $user = $this->makeUser($this->alpha, $role, "{$role}@test.example");

            $this->actingAs($user)->get(route('holidays.index'))->assertForbidden();
            $this->actingAs($user)->post(route('holidays.store'), ['date' => '2026-12-20', 'name' => 'X'])->assertForbidden();
            $this->actingAs($user)->delete(route('holidays.destroy', $holiday))->assertForbidden();
        }

        $this->assertSame(1, Holiday::count());
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get(route('holidays.index'))->assertRedirect(route('login'));
        $this->post(route('holidays.store'), ['date' => '2026-12-16', 'name' => 'X'])->assertRedirect(route('login'));
    }

    public function test_the_dashboard_links_to_holidays_for_admin_and_dispatcher(): void
    {
        foreach ([$this->adminA, $this->dispatcherA] as $user) {
            $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee(route('holidays.index'), false);
        }
    }

    private function makeUser(Provider $provider, string $role, string $email): User
    {
        return User::create([
            'provider_id' => $provider->id,
            'name' => ucfirst($role).' '.$email,
            'email' => $email,
            'password' => 'password',
            'role' => $role,
            'is_active' => true,
        ]);
    }

    private function holiday(Provider $provider, string $date, string $name): Holiday
    {
        return Holiday::create(['provider_id' => $provider->id, 'date' => $date, 'name' => $name]);
    }
}
