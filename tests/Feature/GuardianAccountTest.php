<?php

namespace Tests\Feature;

use App\Models\Guardian;
use App\Models\Provider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** SRS F5: the provider admin creates guardian accounts. Synthetic data only. */
class GuardianAccountTest extends TestCase
{
    use RefreshDatabase;

    private Provider $alpha;
    private Provider $beta;
    private User $adminA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alpha = Provider::create(['name' => 'Alpha Transport', 'type' => 'school', 'is_active' => true]);
        $this->beta = Provider::create(['name' => 'Beta Transport', 'type' => 'school', 'is_active' => true]);
        $this->adminA = $this->makeUser(User::ROLE_ADMIN, 'admin-a@test.example');
    }

    public function test_an_admin_creates_a_guardian_account_and_lands_on_the_link_children_page(): void
    {
        $this->actingAs($this->adminA)->get(route('guardians.create'))->assertOk()->assertSee('name="password"', false);
        $this->actingAs($this->adminA)->get(route('guardians.index'))->assertSee(route('guardians.create'), false);

        $response = $this->actingAs($this->adminA)->post(route('guardians.store'), $this->payload());

        $guardian = Guardian::sole();
        $response->assertRedirect(route('guardians.edit', $guardian))->assertSessionHas('status');

        $user = $guardian->user;
        $this->assertSame([User::ROLE_GUARDIAN, $this->alpha->id, true], [$user->role, $user->provider_id, $user->is_active]);
        $this->assertSame($this->alpha->id, $guardian->provider_id);
        $this->assertSame('01711223344', $user->phone);
        $this->assertTrue(Hash::check('secret-pass-1', $user->password));
    }

    public function test_the_new_guardian_can_sign_in_with_email_or_a_differently_spaced_phone(): void
    {
        $this->actingAs($this->adminA)->post(route('guardians.store'), $this->payload());

        foreach (['mina@test.example', '(017) 1122-3344'] as $login) {
            $this->post(route('logout'));
            $this->post('/login', ['login' => $login, 'password' => 'secret-pass-1'])->assertRedirect(route('dashboard'));
            $this->assertAuthenticatedAs(Guardian::sole()->user);
        }
    }

    public function test_either_email_or_phone_is_enough_but_one_is_required_and_password_is_checked(): void
    {
        $this->actingAs($this->adminA);

        $this->post(route('guardians.store'), $this->payload(['email' => null, 'phone' => ' -() ']))
            ->assertSessionHasErrors(['email', 'phone']);
        $this->post(route('guardians.store'), $this->payload(['password' => 'short']))->assertSessionHasErrors('password');
        $this->assertSame(0, Guardian::count());

        $this->post(route('guardians.store'), $this->payload(['email' => null]))->assertSessionHasNoErrors();
        $this->post(route('guardians.store'), $this->payload(['phone' => null, 'email' => 'other@test.example']))
            ->assertSessionHasNoErrors();
        $this->assertSame(2, Guardian::count());
    }

    public function test_a_duplicate_email_or_phone_is_refused_across_providers_and_spellings(): void
    {
        $this->makeUser(User::ROLE_DRIVER, 'mina@test.example', $this->beta, '01711223344');

        $this->actingAs($this->adminA)
            ->post(route('guardians.store'), $this->payload(['phone' => '017-1122 3344']))
            ->assertSessionHasErrors(['email', 'phone']);

        $this->assertSame(0, Guardian::count());
        $this->assertSame(2, User::count());
    }

    public function test_only_an_admin_may_create_guardian_accounts(): void
    {
        foreach ([User::ROLE_DISPATCHER, User::ROLE_DRIVER, User::ROLE_ATTENDANT, User::ROLE_GUARDIAN] as $role) {
            $user = $this->makeUser($role, "{$role}@test.example");

            $this->actingAs($user)->get(route('guardians.create'))->assertForbidden();
            $this->actingAs($user)->post(route('guardians.store'), $this->payload())->assertForbidden();
        }

        $this->assertSame(0, Guardian::count());
    }

    public function test_a_forged_role_provider_or_status_is_ignored(): void
    {
        $this->actingAs($this->adminA)->post(route('guardians.store'), $this->payload([
            'role' => User::ROLE_ADMIN,
            'provider_id' => $this->beta->id,
            'is_active' => 0,
        ]))->assertSessionHasNoErrors();

        $user = Guardian::sole()->user;
        $this->assertSame([User::ROLE_GUARDIAN, $this->alpha->id, true], [$user->role, $user->provider_id, $user->is_active]);
        $this->assertSame($this->alpha->id, Guardian::sole()->provider_id);
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Mina Parent',
            'email' => 'mina@test.example',
            'phone' => '01711 223-344',
            'password' => 'secret-pass-1',
        ];
    }

    private function makeUser(string $role, string $email, ?Provider $provider = null, ?string $phone = null): User
    {
        return User::create([
            'provider_id' => ($provider ?? $this->alpha)->id,
            'name' => $email,
            'email' => $email,
            'phone' => $phone,
            'password' => 'password-123',
            'role' => $role,
        ]);
    }
}
