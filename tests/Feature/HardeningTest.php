<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Notification;
use App\Models\PaymentAttempt;
use App\Models\Route;
use App\Models\StaffAssignment;
use App\Models\Stop;
use App\Models\Student;
use App\Models\Trip;
use App\Models\User;
use App\Services\BillingService;
use App\Services\NotificationService;
use App\Services\Gateways\GatewayResult;
use App\Services\Gateways\PaymentGateway;
use App\Services\Gateways\SandboxGateway;
use App\Services\OnlinePaymentService;
use App\Services\TripService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class HardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_punctuation_only_login_cannot_match_an_account_without_a_phone(): void
    {
        $provider = \App\Models\Provider::create(['name' => 'P', 'type' => 'school', 'is_active' => true]);
        \App\Models\User::create(['provider_id' => $provider->id, 'name' => 'No Phone', 'email' => 'nophone@example.test', 'password' => 'secret-pass', 'role' => 'driver']);

        foreach (['-', '()'] as $login) {
            $this->post(route('login.store'), ['login' => $login, 'password' => 'secret-pass'])->assertSessionHasErrors('login');
        }
        $this->assertGuest();
    }

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-01 06:00:00'));
        CarbonImmutable::setTestNow(Carbon::now());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    public function test_a_deactivated_user_or_provider_is_logged_out_on_the_next_request(): void
    {
        $this->seed();
        $dispatcher = $this->user('dispatcher@example.com');

        $this->actingAs($dispatcher)->get(route('dashboard'))->assertOk();
        $dispatcher->update(['is_active' => false]);
        $this->get(route('dashboard'))->assertRedirect(route('login'))->assertSessionHasErrors('login');
        $this->assertGuest();

        $admin = $this->user('admin@example.com');
        $admin->provider->update(['is_active' => false]);
        $this->actingAs($admin)->getJson(route('dashboard'))->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_the_demo_password_defaults_locally_and_is_never_reset_by_reseeding(): void
    {
        $this->seed();
        $admin = $this->user('admin@example.com');
        $this->assertTrue(Hash::check('password', $admin->password));

        $admin->update(['password' => 'changed-by-owner']);
        $this->seed();
        $this->assertTrue(Hash::check('changed-by-owner', $admin->fresh()->password));
    }

    public function test_production_seeding_is_refused_without_a_demo_password(): void
    {
        $this->app['env'] = 'production';
        config(['transport.demo_password' => null]);

        try {
            $this->app->make(DatabaseSeeder::class)->setContainer($this->app)->__invoke();
            $this->fail('Seeding should have been refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('DEMO_PASSWORD', $e->getMessage());
        }

        $this->assertSame(0, User::count());

        config(['transport.demo_password' => 'from-the-environment']);
        $this->app->make(DatabaseSeeder::class)->setContainer($this->app)->__invoke();
        $this->assertTrue(Hash::check('from-the-environment', $this->user('admin@example.com')->password));
    }

    public function test_respelling_the_login_identifier_does_not_reset_the_throttle(): void
    {
        $this->seed();

        foreach (['01700-000001', '017 0000 0001', '(017)00000001', '0170000-0001', '01700 000001'] as $spelling) {
            $this->post(route('login.store'), ['login' => $spelling, 'password' => 'wrong']);
        }

        $this->post(route('login.store'), ['login' => '01700000001', 'password' => 'password'])
            ->assertSessionHasErrors('login');
        $this->assertGuest();
        $this->assertStringContainsString('Too many', session('errors')->first('login'));
    }

    public function test_online_payment_is_hidden_and_politely_refused_without_a_usable_gateway(): void
    {
        $this->seed();
        $guardian = $this->user('guardian2@example.com');
        $invoice = Invoice::where('student_id', Student::where('name', 'Nabil Islam')->value('id'))->firstOrFail();
        $pay = ['method' => 'bkash', 'amount' => '10', 'mobile' => '01712345678'];
        $this->withoutMiddleware(ValidateCsrfToken::class);

        foreach (['production' => 'sandbox', 'testing' => 'nothing'] as $env => $driver) {
            $this->app['env'] = $env;
            config(['transport.billing.gateway.driver' => $driver]);

            $this->actingAs($guardian)->get(route('invoices.show', $invoice))
                ->assertOk()->assertDontSee('Pay now')->assertSee('Online payment is not available');
            $this->actingAs($guardian)->from(route('invoices.show', $invoice))->post(route('invoices.pay', $invoice), $pay)
                ->assertRedirect(route('invoices.show', $invoice))->assertSessionHasErrors('payment');
        }

        $this->assertSame(0, PaymentAttempt::count());
    }

    public function test_a_guardian_of_only_inactive_students_no_longer_sees_their_trips(): void
    {
        $this->seed();
        $guardian = $this->user('guardian2@example.com');
        app(TripService::class)->generateDailyTrips($guardian->provider_id, CarbonImmutable::today());
        $trip = Trip::where('route_id', Route::where('name', 'Gulshan Line')->value('id'))->firstOrFail();

        $this->assertTrue($trip->isVisibleTo($guardian));
        Student::where('route_id', $trip->route_id)->update(['status' => Student::STATUS_INACTIVE]);

        $this->assertFalse($trip->isVisibleTo($guardian));
        $this->actingAs($guardian)->get(route('trips.show', $trip))->assertNotFound();
        $this->actingAs($guardian)->getJson(route('trips.live', $trip))->assertNotFound();
    }

    public function test_stop_names_are_escaped_for_the_driver_map_tooltip(): void
    {
        $this->seed();
        $driver = $this->user('driver@example.com');
        Stop::where('name', 'Dhanmondi 27')->update(['name' => '<img src=x onerror=alert(1)>']);
        app(TripService::class)->generateDailyTrips($driver->provider_id, CarbonImmutable::today());
        $trip = Trip::where('driver_id', $driver->id)->firstOrFail();

        $this->actingAs($driver)->get(route('trips.drive', $trip))
            ->assertOk()->assertSee('\u0026lt;img src=x', false)->assertDontSee('\u003Cimg', false);
    }

    public function test_a_stop_used_by_past_trips_cannot_be_deleted(): void
    {
        $this->seed();
        $admin = $this->user('admin@example.com');
        app(TripService::class)->generateDailyTrips($admin->provider_id, CarbonImmutable::today());
        $stop = Stop::where('name', 'Dhanmondi 27')->firstOrFail();
        $stop->routeStops()->delete();

        $this->actingAs($admin)->delete(route('stops.destroy', $stop))->assertSessionHasErrors('stop');
        $this->assertModelExists($stop);
        $this->assertFalse($stop->fresh()->canBeDeleted());
    }

    public function test_only_implemented_checklist_routes_exist_and_time_inputs_are_labelled(): void
    {
        foreach (['create', 'show', 'edit', 'update', 'destroy'] as $action) {
            $this->assertFalse(app('router')->has("trips.checklist.{$action}"), $action);
        }

        $this->seed();
        $route = Route::where('name', 'Dhanmondi Line')->firstOrFail();

        $this->actingAs($this->user('admin@example.com'))->get(route('routes.edit', $route))
            ->assertSee('aria-label="Morning pickup time at Dhanmondi 27"', false)
            ->assertSee('aria-label="Afternoon dropoff time at Dhanmondi 27"', false);
    }

    public function test_long_names_cannot_overflow_a_notification_title(): void
    {
        $this->seed();
        $user = $this->user('guardian@example.com');

        app(NotificationService::class)->send([$user], 'boarding_boarded', str_repeat('ন', 300).': Boarded', 'Body');

        $this->assertSame(255, mb_strlen(Notification::where('user_id', $user->id)->latest('id')->value('title')));
    }

    public function test_every_demo_crew_has_an_active_attendant_and_no_one_is_double_booked(): void
    {
        $this->seed();
        $providerId = Route::where('name', 'Dhanmondi Line')->value('provider_id');
        $active = fn (string $role) => User::where(['provider_id' => $providerId, 'role' => $role, 'is_active' => true])->pluck('id');
        $crews = StaffAssignment::where('is_active', true)->get();

        foreach ($crews as $crew) {
            $this->assertContains($crew->attendant_id, $active(User::ROLE_ATTENDANT));
            $this->assertContains($crew->driver_id, $active(User::ROLE_DRIVER));
        }
        foreach ($crews->groupBy('shift') as $shift) {
            foreach (['driver_id', 'attendant_id', 'vehicle_id'] as $seat) {
                $this->assertSame($shift->count(), $shift->unique($seat)->count(), $seat);
            }
        }
        $this->assertGreaterThanOrEqual(4, $active(User::ROLE_ATTENDANT)->count());
        $this->assertGreaterThanOrEqual(4, $active(User::ROLE_DRIVER)->count());
    }

    public function test_long_payment_failure_reasons_are_cut_to_fit_the_column(): void
    {
        $this->seed();
        $guardian = $this->user('guardian2@example.com');
        $invoice = Invoice::where('student_id', Student::where('name', 'Nabil Islam')->value('id'))->firstOrFail();
        $card = ['number' => '4242424242424242', 'expiry' => '12/30', 'cvv' => '123', 'name' => null];
        $long = str_repeat('very long reason ', 40);

        $this->app->bind(PaymentGateway::class, fn () => new class($long) extends SandboxGateway {
            public function __construct(private string $why) {}

            public function chargeCard(PaymentAttempt $attempt, array $card): GatewayResult
            {
                return GatewayResult::declined($this->why);
            }
        });
        $declined = app(OnlinePaymentService::class)->payByCard($invoice, $guardian, $card, 'debit', 10);
        $this->assertLessThanOrEqual(255, mb_strlen($declined->fresh()->failure_reason));

        // The refund reference at the end of the message survives the cut.
        $this->app->bind(PaymentGateway::class, fn () => new SandboxGateway);
        $this->mock(BillingService::class)->shouldReceive('recordPayment')
            ->andThrow(ValidationException::withMessages(['payment' => $long]));
        $refunded = app(OnlinePaymentService::class)->payByCard($invoice, $guardian, $card, 'debit', 10)->fresh();
        $this->assertLessThanOrEqual(255, mb_strlen($refunded->failure_reason));
        $this->assertStringEndsWith("(refund {$refunded->refund_reference}).", $refunded->failure_reason);
    }
}
