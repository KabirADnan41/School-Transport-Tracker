<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\Provider;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** F12 and F20 are placeholders; the alert list other features depend on stays, read-only. */
class RemovedFeaturePlaceholdersTest extends TestCase
{
    use RefreshDatabase;

    private Provider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = Provider::create(['name' => 'Alpha Transport', 'type' => 'school', 'is_active' => true]);
    }

    public function test_placeholders_load_for_the_same_roles_as_before_and_offer_no_form(): void
    {
        $pages = [
            'absences.index' => [User::ROLE_GUARDIAN, User::ROLE_DISPATCHER],
            'notices.index' => [User::ROLE_ADMIN, User::ROLE_DISPATCHER, User::ROLE_GUARDIAN],
            'notices.create' => [User::ROLE_ADMIN, User::ROLE_DISPATCHER],
        ];

        foreach (array_keys(User::ROLES) as $role) {
            $user = $this->makeUser($role);

            foreach ($pages as $name => $allowed) {
                $response = $this->actingAs($user)->get(route($name));

                if (! in_array($role, $allowed, true)) {
                    $response->assertForbidden();

                    continue;
                }

                $response->assertOk()->assertSee('not implemented')
                    ->assertDontSee('name="start_date"', false)->assertDontSee('name="body"', false);
            }
        }
    }

    public function test_the_submit_routes_are_gone(): void
    {
        foreach (['absences.store', 'absences.cancel', 'notices.store', 'notifications.read', 'notifications.read-all'] as $name) {
            $this->assertFalse(Route::has($name), $name);
        }

        $this->actingAs($this->makeUser(User::ROLE_GUARDIAN))->post('/absences')->assertStatus(405);
        $this->actingAs($this->makeUser(User::ROLE_ADMIN))->post('/notices')->assertStatus(405);
    }

    public function test_every_role_still_reads_only_its_own_alerts(): void
    {
        $mine = $this->makeUser(User::ROLE_GUARDIAN);
        $other = $this->makeUser(User::ROLE_GUARDIAN);
        app(NotificationService::class)->send([$mine], 'boarding', 'Mine boarded', 'On the van');
        app(NotificationService::class)->send([$other], 'boarding', 'Theirs boarded', 'On the van');

        $this->actingAs($mine)->get(route('notifications.index'))->assertOk()
            ->assertSee('Mine boarded')->assertDontSee('Theirs boarded')->assertDontSee('Mark as read');
        $this->assertSame(2, Notification::count());

        foreach (array_keys(User::ROLES) as $role) {
            $this->actingAs($this->makeUser($role))->get(route('notifications.index'))->assertOk()->assertDontSee('Mine boarded');
        }
    }

    public function test_alerts_stay_reachable_from_the_header_and_dashboard_and_need_a_login(): void
    {
        $this->get(route('notifications.index'))->assertRedirect(route('login'));

        foreach (array_keys(User::ROLES) as $role) {
            $this->actingAs($this->makeUser($role))->get(route('dashboard'))->assertOk()
                ->assertSee('aria-label="Notifications"', false)
                ->assertViewHas('links', fn (array $links) => in_array('notifications.index', array_column($links, 0), true));
        }
    }

    private function makeUser(string $role): User
    {
        static $n = 0;
        $n++;

        return User::create([
            'provider_id' => $this->provider->id, 'name' => ucfirst($role)." {$n}", 'email' => "{$role}{$n}@test.example",
            'password' => 'password', 'role' => $role, 'is_active' => true,
        ]);
    }
}
