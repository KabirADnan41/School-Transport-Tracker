<?php

namespace Tests\Feature;

use App\Models\BoardingEvent;
use App\Models\Guardian;
use App\Models\Notice;
use App\Models\Notification;
use App\Models\Provider;
use App\Models\Route;
use App\Models\Student;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * SRS F20: provider notices (one route or all routes) and the in-app notification list.
 * Synthetic data only; independent of the demo seeder.
 */
class NoticeNotificationTest extends TestCase
{
    use RefreshDatabase;

    private Provider $alpha;

    private Provider $beta;

    private User $adminA;

    private User $dispatcherA;

    private Route $north;

    private Route $south;

    private Route $betaRoute;

    private User $northParent;

    private User $southParent;

    private User $betaParent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alpha = Provider::create(['name' => 'Alpha Transport', 'type' => 'school', 'is_active' => true]);
        $this->beta = Provider::create(['name' => 'Beta Transport', 'type' => 'school', 'is_active' => true]);

        $this->adminA = $this->makeUser($this->alpha, User::ROLE_ADMIN, 'admin-a');
        $this->dispatcherA = $this->makeUser($this->alpha, User::ROLE_DISPATCHER, 'dispatch-a');

        $this->north = $this->makeRoute($this->alpha, 'North Line');
        $this->south = $this->makeRoute($this->alpha, 'South Line');
        $this->betaRoute = $this->makeRoute($this->beta, 'Beta Line');

        $this->northParent = $this->makeParent($this->alpha, 'north', [$this->north]);
        $this->southParent = $this->makeParent($this->alpha, 'south', [$this->south]);
        $this->betaParent = $this->makeParent($this->beta, 'beta', [$this->betaRoute]);
    }

    public function test_a_route_notice_reaches_only_the_guardians_of_that_route(): void
    {
        $this->actingAs($this->dispatcherA)
            ->post(route('notices.store'), ['submission_token' => (string) Str::uuid(), 'route_id' => $this->north->id, 'title' => 'Road works', 'body' => "Line one\nLine two"])
            ->assertRedirect(route('notices.index'));

        $notice = Notice::sole();
        $this->assertSame($this->alpha->id, $notice->provider_id);
        $this->assertSame($this->north->id, $notice->route_id);
        $this->assertSame($this->dispatcherA->id, $notice->posted_by);
        $this->assertNotNull($notice->published_at);

        $sent = Notification::sole();
        $this->assertSame(
            [$this->northParent->id, 'notice', 'Road works', "Line one\nLine two", false],
            [$sent->user_id, $sent->type, $sent->title, $sent->body, $sent->is_read],
        );
    }

    public function test_an_all_routes_notice_reaches_the_whole_provider_once_each_and_nobody_else(): void
    {
        $both = $this->makeParent($this->alpha, 'both', [$this->north, $this->south]);

        $this->actingAs($this->adminA)
            ->post(route('notices.store'), ['submission_token' => (string) Str::uuid(), 'route_id' => 'all', 'title' => 'Fees', 'body' => 'New fee schedule.'])
            ->assertRedirect(route('notices.index'));

        $this->assertNull(Notice::sole()->route_id);
        $this->assertEqualsCanonicalizing(
            [$this->northParent->id, $this->southParent->id, $both->id],
            Notification::pluck('user_id')->all(),
        );
    }

    public function test_families_of_inactive_or_suspended_students_are_not_sent_notices(): void
    {
        $this->northParent->guardian->students()->update(['status' => Student::STATUS_INACTIVE]);
        $this->southParent->guardian->students()->update(['status' => Student::STATUS_SUSPENDED]);

        $this->actingAs($this->adminA)
            ->post(route('notices.store'), ['submission_token' => (string) Str::uuid(), 'route_id' => 'all', 'title' => 'T', 'body' => 'B']);

        $this->assertSame(1, Notice::count());
        $this->assertSame([], Notification::pluck('user_id')->all());

        // Until the dues are paid, a suspended child's family does not see route notices either.
        $this->actingAs($this->southParent)->get(route('notices.index'))->assertOk()->assertDontSee('>T<', false);
    }

    public function test_a_blank_missing_foreign_or_malformed_route_never_publishes(): void
    {
        $this->actingAs($this->adminA);

        foreach ([[], ['route_id' => ''], ['route_id' => $this->betaRoute->id], ['route_id' => $this->north->id.'abc'], ['route_id' => [$this->north->id]]] as $route) {
            $this->post(route('notices.store'), $route + ['title' => 'T', 'body' => 'B'])
                ->assertSessionHasErrors('route_id');
        }

        $this->assertSame(0, Notice::count());
        $this->assertSame(0, Notification::count());
    }

    public function test_title_and_body_are_validated(): void
    {
        $this->actingAs($this->adminA);

        $this->post(route('notices.store'), ['submission_token' => (string) Str::uuid(), 'route_id' => 'all'])->assertSessionHasErrors(['title', 'body']);
        $this->post(route('notices.store'), ['submission_token' => (string) Str::uuid(), 'route_id' => 'all', 'title' => "a\nb", 'body' => str_repeat('x', 2001)])
            ->assertSessionHasErrors(['title', 'body']);
        $this->post(route('notices.store'), ['submission_token' => (string) Str::uuid(), 'route_id' => 'all', 'title' => str_repeat('x', 151), 'body' => 'B'])
            ->assertSessionHasErrors('title');

        $this->assertSame(0, Notice::count());
    }

    public function test_publishing_is_all_or_nothing(): void
    {
        $count = 0;
        Notification::creating(function () use (&$count) {
            if (++$count === 2) {
                throw new RuntimeException('boom');
            }
        });

        $this->actingAs($this->adminA)
            ->post(route('notices.store'), ['submission_token' => (string) Str::uuid(), 'route_id' => 'all', 'title' => 'T', 'body' => 'B'])
            ->assertStatus(500);

        $this->assertSame(0, Notice::count());
        $this->assertSame(0, Notification::count());
    }

    public function test_only_admin_and_dispatcher_can_post_and_drivers_cannot_read_notices(): void
    {
        foreach ([User::ROLE_GUARDIAN, User::ROLE_DRIVER, User::ROLE_ATTENDANT] as $role) {
            $user = $role === User::ROLE_GUARDIAN ? $this->northParent : $this->makeUser($this->alpha, $role, $role);

            $this->actingAs($user)->get(route('notices.create'))->assertForbidden();
            $this->actingAs($user)->post(route('notices.store'), ['submission_token' => (string) Str::uuid(), 'route_id' => 'all', 'title' => 'T', 'body' => 'B'])->assertForbidden();
            $this->actingAs($user)->get(route('notices.index'))->assertStatus($role === User::ROLE_GUARDIAN ? 200 : 403);
        }

        $this->actingAs($this->adminA)->get(route('notices.create'))->assertOk()->assertSee('North Line')->assertDontSee('Beta Line');
        $this->assertSame(0, Notice::count());
    }

    public function test_guardians_see_their_route_and_provider_wide_notices_only(): void
    {
        $this->notice($this->alpha, $this->north, 'For north');
        $this->notice($this->alpha, $this->south, 'For south');
        $this->notice($this->alpha, null, 'For everyone');
        $this->notice($this->beta, null, 'Beta broadcast');

        $this->actingAs($this->northParent)->get(route('notices.index'))->assertOk()
            ->assertSee('For north')->assertSee('For everyone')
            ->assertDontSee('For south')->assertDontSee('Beta broadcast')
            ->assertDontSee('Post a notice');

        $this->actingAs($this->dispatcherA)->get(route('notices.index'))->assertOk()
            ->assertSee('For north')->assertSee('For south')->assertSee('For everyone')
            ->assertSee('Post a notice')->assertDontSee('Beta broadcast');

        // A guardian with no child on a route is nobody's audience: not even the provider-wide notice is theirs.
        $noProfile = $this->makeUser($this->alpha, User::ROLE_GUARDIAN, 'no-profile');
        $this->actingAs($noProfile)->get(route('notices.index'))->assertOk()
            ->assertDontSee('For everyone')->assertDontSee('For north');
    }

    public function test_every_role_sees_only_its_own_notifications_and_an_unread_count(): void
    {
        foreach (array_keys(User::ROLES) as $role) {
            $user = $this->makeUser($this->alpha, $role, "list-{$role}");
            $this->notification($user, "Mine {$role}");
            $this->notification($user, 'Old one', read: true);
            $this->notification($this->northParent, 'Someone else');

            $this->actingAs($user)->get(route('notifications.index'))->assertOk()
                ->assertSee("Mine {$role}")->assertDontSee('Someone else')
                ->assertSee('Notifications, 1 unread');

            $this->actingAs($user)->get(route('dashboard'))->assertSee(route('notifications.index'));
        }
    }

    public function test_marking_read_is_limited_to_the_owner(): void
    {
        $mine = $this->notification($this->northParent, 'Mine');
        $alsoMine = $this->notification($this->northParent, 'Also mine');
        $theirs = $this->notification($this->southParent, 'Theirs');
        $foreign = $this->notification($this->betaParent, 'Foreign');

        $this->actingAs($this->northParent);
        $this->post(route('notifications.read', $theirs))->assertNotFound();
        $this->post(route('notifications.read', $foreign))->assertNotFound();

        $this->post(route('notifications.read', $mine))->assertRedirect();
        $this->assertTrue($mine->fresh()->is_read);
        $this->assertFalse($alsoMine->fresh()->is_read);

        $this->post(route('notifications.read-all'))->assertRedirect();
        $this->assertTrue($alsoMine->fresh()->is_read);
        $this->assertFalse($theirs->fresh()->is_read);
        $this->assertFalse($foreign->fresh()->is_read);
    }

    public function test_guests_are_sent_to_login_which_still_renders(): void
    {
        $this->get(route('notifications.index'))->assertRedirect(route('login'));
        $this->get(route('notices.index'))->assertRedirect(route('login'));
        $this->get(route('login'))->assertOk()->assertDontSee('unread');
    }

    /** An existing producer (F15 unattended drop) must show up in the same list. */
    public function test_a_notification_from_an_existing_producer_appears_in_the_list(): void
    {
        $vehicle = Vehicle::create([
            'provider_id' => $this->alpha->id, 'registration_number' => 'DHAKA-11-1', 'capacity' => 30,
            'fitness_expiry_date' => now()->addYear()->toDateString(), 'status' => Vehicle::STATUS_ACTIVE,
        ]);
        $attendant = $this->makeUser($this->alpha, User::ROLE_ATTENDANT, 'attendant');
        $trip = Trip::create([
            'provider_id' => $this->alpha->id, 'route_id' => $this->north->id, 'vehicle_id' => $vehicle->id,
            'driver_id' => $this->makeUser($this->alpha, User::ROLE_DRIVER, 'trip-driver')->id,
            'attendant_id' => $attendant->id, 'trip_date' => today(), 'shift' => 'afternoon', 'status' => Trip::STATUS_IN_PROGRESS,
        ]);
        $event = BoardingEvent::create([
            'trip_id' => $trip->id, 'student_id' => $this->northParent->guardian->students()->sole()->id,
            'attendant_id' => $attendant->id, 'boarding_status' => BoardingEvent::BOARDING_BOARDED,
            'handover_status' => BoardingEvent::HANDOVER_PENDING, 'boarded_at' => now(),
        ]);

        $this->actingAs($attendant)->post(route('handover.unattended', $event))->assertSessionHasNoErrors();

        $this->actingAs($this->northParent)->get(route('notifications.index'))
            ->assertOk()->assertSee('No one at stop for');
        $this->actingAs($this->dispatcherA)->get(route('notifications.index'))
            ->assertOk()->assertSee('Unattended drop');
    }

    public function test_submitting_the_same_form_twice_publishes_and_notifies_once(): void
    {
        $form = ['submission_token' => (string) Str::uuid(), 'route_id' => $this->north->id, 'title' => 'Road works', 'body' => 'Detour today'];

        $this->actingAs($this->adminA)->post(route('notices.store'), $form)->assertRedirect(route('notices.index'))
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'Notice published. 1 guardian notified'));
        $this->actingAs($this->adminA)->post(route('notices.store'), $form)->assertRedirect(route('notices.index'))
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'already published'));

        $this->assertSame(1, Notice::count());
        $this->assertSame(1, Notification::where('user_id', $this->northParent->id)->where('type', 'notice')->count());

        // A new form (new token) is a new notice.
        $this->actingAs($this->adminA)->post(route('notices.store'), ['submission_token' => (string) Str::uuid()] + $form);
        $this->assertSame(2, Notice::count());
        $this->assertSame(2, Notification::where('user_id', $this->northParent->id)->where('type', 'notice')->count());
    }

    public function test_the_database_refuses_a_second_notice_with_the_same_token(): void
    {
        $token = (string) Str::uuid();
        $row = ['provider_id' => $this->alpha->id, 'title' => 'T', 'body' => 'B', 'submission_token' => $token, 'created_at' => now(), 'updated_at' => now()];

        \Illuminate\Support\Facades\DB::table('notices')->insert($row);
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        \Illuminate\Support\Facades\DB::table('notices')->insert($row);
    }

    public function test_a_missing_or_malformed_token_is_rejected(): void
    {
        $form = ['route_id' => 'all', 'title' => 'T', 'body' => 'B'];

        $this->actingAs($this->adminA)->post(route('notices.store'), $form)->assertSessionHasErrors('submission_token');
        $this->actingAs($this->adminA)->post(route('notices.store'), $form + ['submission_token' => 'not-a-uuid'])->assertSessionHasErrors('submission_token');
        $this->assertSame(0, Notice::count());
    }

    public function test_the_publish_form_carries_a_fresh_token(): void
    {
        $first = $this->actingAs($this->adminA)->get(route('notices.create'))->assertOk()->getContent();
        $second = $this->actingAs($this->adminA)->get(route('notices.create'))->getContent();

        preg_match('/name="submission_token" value="([0-9a-f-]{36})"/', $first, $a);
        preg_match('/name="submission_token" value="([0-9a-f-]{36})"/', $second, $b);

        $this->assertNotEmpty($a);
        $this->assertNotSame($a[1], $b[1]);
    }

    public function test_a_deactivated_guardian_is_not_notified_or_counted(): void
    {
        $this->northParent->update(['is_active' => false]);

        $this->actingAs($this->adminA)
            ->post(route('notices.store'), ['submission_token' => (string) Str::uuid(), 'route_id' => $this->north->id, 'title' => 'Road works', 'body' => 'Detour'])
            ->assertSessionHas('status', fn ($s) => str_contains($s, '0 guardians notified'));

        $this->assertSame(1, Notice::count()); // still published
        $this->assertSame(0, Notification::where('user_id', $this->northParent->id)->count());
    }

    private function makeUser(Provider $provider, string $role, string $slug): User
    {
        return User::create([
            'provider_id' => $provider->id, 'name' => ucfirst($slug), 'email' => "{$slug}@test.example",
            'password' => 'password', 'role' => $role, 'is_active' => true,
        ]);
    }

    private function makeRoute(Provider $provider, string $name): Route
    {
        return Route::create(['provider_id' => $provider->id, 'name' => $name, 'monthly_fee' => 1000, 'is_active' => true]);
    }

    /** @param  list<Route>  $routes  one child is enrolled on each */
    private function makeParent(Provider $provider, string $slug, array $routes): User
    {
        $user = $this->makeUser($provider, User::ROLE_GUARDIAN, "parent-{$slug}");
        $guardian = Guardian::create(['user_id' => $user->id, 'provider_id' => $provider->id]);

        foreach ($routes as $route) {
            $guardian->students()->attach(Student::create([
                'provider_id' => $provider->id, 'route_id' => $route->id,
                'name' => "Child {$slug} {$route->id}", 'status' => Student::STATUS_ACTIVE,
            ]));
        }

        return $user;
    }

    private function notice(Provider $provider, ?Route $route, string $title): Notice
    {
        return Notice::create([
            'provider_id' => $provider->id, 'route_id' => $route?->id, 'title' => $title, 'body' => 'Body', 'published_at' => now(),
        ]);
    }

    private function notification(User $user, string $title, bool $read = false): Notification
    {
        return Notification::create(['user_id' => $user->id, 'type' => 'notice', 'title' => $title, 'body' => 'Body', 'is_read' => $read]);
    }
}
