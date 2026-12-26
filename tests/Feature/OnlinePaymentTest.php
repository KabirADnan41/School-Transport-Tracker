<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Notification;
use App\Models\PaymentAttempt;
use App\Models\Provider;
use App\Models\Student;
use App\Models\User;
use App\Services\BillingService;
use App\Services\Gateways\PaymentGateway;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/** Guardians paying an invoice online: bKash, Nagad and Visa / Mastercard (sandbox gateway). */
class OnlinePaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $guardian;

    private Invoice $invoice; // Nabil Islam, October, BDT 4,000, unpaid and overdue

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-01 06:00:00'));
        CarbonImmutable::setTestNow(Carbon::now());

        $this->seed();
        $this->guardian = User::where('email', 'guardian2@example.com')->firstOrFail();
        $this->invoice = Invoice::where('student_id', Student::where('name', 'Nabil Islam')->value('id'))->where('billing_month', '2026-10')->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_paying_with_bkash_needs_the_code_and_pin_and_then_records_the_payment(): void
    {
        $this->actingAs($this->guardian)
            ->post(route('invoices.pay', $this->invoice), ['method' => 'bkash', 'amount' => '4000', 'mobile' => '+880 1712-345678'])
            ->assertRedirect()
            ->assertSessionHas('sandbox_code');

        $attempt = PaymentAttempt::firstOrFail();
        $this->assertSame('017••••5678', $attempt->account);   // the number is stored masked
        $this->assertSame(0, $this->invoice->payments()->count()); // nothing is paid yet

        $code = session('sandbox_code');
        $this->actingAs($this->guardian)->get(route('payment-attempts.show', $attempt))->assertOk()->assertSee('Approve the bKash payment');

        $this->actingAs($this->guardian)
            ->post(route('payment-attempts.confirm', $attempt), ['code' => $code, 'pin' => '12345'])
            ->assertRedirect(route('invoices.show', $this->invoice))
            ->assertSessionHas('status');

        $payment = $this->invoice->payments()->firstOrFail();
        $this->assertSame('bkash', $payment->method);
        $this->assertStringStartsWith('SBX-BKASH-', $payment->transaction_id);
        $this->assertNull($payment->recorded_by);
        $this->assertSame(Invoice::STATUS_PAID, $this->invoice->fresh()->status);
        $this->assertSame(PaymentAttempt::SUCCEEDED, $attempt->fresh()->status);
        $this->assertTrue(Notification::where('user_id', $this->guardian->id)->where('type', 'payment_received')->exists());

        $this->actingAs(User::where('email', 'admin@example.com')->first())
            ->get(route('invoices.show', $this->invoice))->assertSee('Paid online')->assertSee('SBX-BKASH-');
    }

    public function test_nagad_works_the_same_way_and_a_partial_amount_is_allowed(): void
    {
        $this->actingAs($this->guardian)->post(route('invoices.pay', $this->invoice), ['method' => 'nagad', 'amount' => '1000', 'mobile' => '01812345678']);
        $attempt = PaymentAttempt::firstOrFail();
        $this->actingAs($this->guardian)->post(route('payment-attempts.confirm', $attempt), ['code' => session('sandbox_code'), 'pin' => '12345']);

        $this->assertSame('nagad', $this->invoice->payments()->firstOrFail()->method);
        $this->assertSame('3000.00', $this->invoice->fresh()->balance());
        $this->assertSame(Invoice::STATUS_OVERDUE, $this->invoice->fresh()->status);
    }

    public function test_a_wrong_pin_or_code_is_refused_and_three_tries_cancel_the_payment(): void
    {
        $this->actingAs($this->guardian)->post(route('invoices.pay', $this->invoice), ['method' => 'bkash', 'amount' => '4000', 'mobile' => '01712345678']);
        $attempt = PaymentAttempt::firstOrFail();
        $code = session('sandbox_code');

        $this->actingAs($this->guardian)->post(route('payment-attempts.confirm', $attempt), ['code' => $code, 'pin' => '00000'])->assertSessionHasErrors(['code' => 'Wrong PIN.']);
        $this->actingAs($this->guardian)->post(route('payment-attempts.confirm', $attempt), ['code' => '000000', 'pin' => '12345'])->assertSessionHasErrors('code');
        $this->assertSame(PaymentAttempt::PENDING, $attempt->fresh()->status);

        $this->actingAs($this->guardian)->post(route('payment-attempts.confirm', $attempt), ['code' => $code, 'pin' => '11111'])
            ->assertRedirect(route('invoices.show', $this->invoice))->assertSessionHasErrors('payment');

        $this->assertSame(PaymentAttempt::FAILED, $attempt->fresh()->status);
        $this->assertSame(0, $this->invoice->payments()->count());

        // Even the right code and PIN cannot revive a failed attempt.
        $this->actingAs($this->guardian)->post(route('payment-attempts.confirm', $attempt), ['code' => $code, 'pin' => '12345']);
        $this->assertSame(0, $this->invoice->payments()->count());
    }

    public function test_an_expired_wallet_payment_cannot_be_confirmed(): void
    {
        $this->actingAs($this->guardian)->post(route('invoices.pay', $this->invoice), ['method' => 'bkash', 'amount' => '4000', 'mobile' => '01712345678']);
        $attempt = PaymentAttempt::firstOrFail();
        $code = session('sandbox_code');

        Carbon::setTestNow(Carbon::now()->addMinutes(11));
        $this->actingAs($this->guardian)->post(route('payment-attempts.confirm', $attempt), ['code' => $code, 'pin' => '12345']);

        $this->assertSame(PaymentAttempt::FAILED, $attempt->fresh()->status);
        $this->assertSame(0, $this->invoice->payments()->count());
    }

    public function test_a_wallet_with_no_balance_or_a_bad_number_fails(): void
    {
        $this->actingAs($this->guardian)->post(route('invoices.pay', $this->invoice), ['method' => 'bkash', 'amount' => '4000', 'mobile' => '12345'])
            ->assertSessionHasErrors('mobile');
        $this->assertSame(0, PaymentAttempt::count());

        $this->actingAs($this->guardian)->post(route('invoices.pay', $this->invoice), ['method' => 'nagad', 'amount' => '4000', 'mobile' => '01700000000']);
        $this->actingAs($this->guardian)->post(route('payment-attempts.confirm', PaymentAttempt::firstOrFail()), ['code' => session('sandbox_code'), 'pin' => '12345'])
            ->assertSessionHasErrors(['code' => 'Insufficient balance in the wallet.']);

        // The wallet can be topped up, so the attempt stays open and nothing is recorded.
        $this->assertSame(PaymentAttempt::PENDING, PaymentAttempt::firstOrFail()->status);
        $this->assertSame(0, $this->invoice->payments()->count());
    }

    public function test_a_visa_card_pays_at_once_and_the_card_number_is_never_stored(): void
    {
        $this->actingAs($this->guardian)->post(route('invoices.pay', $this->invoice), [
            'method' => 'card', 'amount' => '4000', 'card_type' => 'credit', 'card_name' => 'Farhana Islam',
            'card_number' => '4242 4242 4242 4242', 'card_expiry' => '12/30', 'card_cvv' => '123',
        ])->assertRedirect(route('invoices.show', $this->invoice))->assertSessionHas('status');

        $payment = $this->invoice->payments()->firstOrFail();
        $this->assertSame('card', $payment->method);
        $this->assertStringStartsWith('SBX-CARD-', $payment->transaction_id);

        $attempt = PaymentAttempt::firstOrFail();
        $this->assertSame('Visa •••• 4242', $attempt->account);
        $this->assertSame('credit', $attempt->card_type);

        $stored = json_encode(\DB::table('payment_attempts')->get()).json_encode(\DB::table('payments')->get()).json_encode(\DB::table('notifications')->get());
        $this->assertStringNotContainsString('4242424242424242', $stored);
        $this->assertStringNotContainsString('123"', json_encode($attempt->getAttributes()));
    }

    public function test_declined_cards_and_invalid_card_details_do_not_pay_and_are_not_kept_in_the_form(): void
    {
        $card = ['method' => 'card', 'amount' => '4000', 'card_type' => 'debit', 'card_number' => '4000000000000002', 'card_expiry' => '12/30', 'card_cvv' => '123'];

        $this->actingAs($this->guardian)->post(route('invoices.pay', $this->invoice), $card)->assertSessionHasErrors('payment');
        $this->assertStringContainsString('declined', PaymentAttempt::firstOrFail()->failure_reason);

        $this->actingAs($this->guardian)->post(route('invoices.pay', $this->invoice), ['card_number' => '4000000000009995'] + $card)->assertSessionHasErrors('payment');
        $this->assertStringContainsString('Insufficient funds', PaymentAttempt::latest('id')->firstOrFail()->failure_reason);

        $bad = $this->actingAs($this->guardian)->from(route('invoices.show', $this->invoice));
        $bad->post(route('invoices.pay', $this->invoice), ['card_number' => '4242424242424241'] + $card)->assertSessionHasErrors('card_number');   // fails the checksum
        $bad->post(route('invoices.pay', $this->invoice), ['card_number' => '378282246310005'] + $card)->assertSessionHasErrors('card_number');     // American Express: not accepted
        $bad->post(route('invoices.pay', $this->invoice), ['card_number' => '4242424242424242', 'card_expiry' => '10/26'] + $card)->assertSessionHasErrors('card_expiry');
        $bad->post(route('invoices.pay', $this->invoice), ['card_number' => '4242424242424242', 'card_cvv' => '12'] + $card)->assertSessionHasErrors('card_cvv');

        $this->assertSame(0, $this->invoice->payments()->count());
        $this->assertNull(session()->getOldInput('card_number'));
        $this->assertNull(session()->getOldInput('card_cvv'));
    }

    public function test_mastercard_is_accepted_and_the_amount_cannot_exceed_the_balance(): void
    {
        $this->actingAs($this->guardian)->post(route('invoices.pay', $this->invoice), [
            'method' => 'card', 'amount' => '4000.01', 'card_type' => 'debit', 'card_number' => '5555555555554444', 'card_expiry' => '12/30', 'card_cvv' => '123',
        ])->assertSessionHasErrors('amount');
        $this->assertSame(0, PaymentAttempt::count());

        $this->actingAs($this->guardian)->post(route('invoices.pay', $this->invoice), [
            'method' => 'card', 'amount' => '500', 'card_type' => 'debit', 'card_number' => '5555555555554444', 'card_expiry' => '12/30', 'card_cvv' => '123',
        ]);
        $this->assertSame('Mastercard •••• 4444', PaymentAttempt::firstOrFail()->account);
        $this->assertSame('3500.00', $this->invoice->fresh()->balance());
    }

    public function test_paying_online_lifts_a_suspension_straight_away(): void
    {
        app(BillingService::class)->enforceOverdueSuspensions(Provider::firstOrFail()->id);
        $student = Student::where('name', 'Nabil Islam')->firstOrFail();
        $this->assertTrue($student->isSuspended());

        $this->actingAs($this->guardian)->post(route('invoices.pay', $this->invoice), [
            'method' => 'card', 'amount' => '4000', 'card_type' => 'debit', 'card_number' => '4242424242424242', 'card_expiry' => '12/30', 'card_cvv' => '123',
        ]);

        $this->assertFalse($student->fresh()->isSuspended());
        $this->assertTrue(Notification::where('user_id', $this->guardian->id)->where('type', 'service_restored')->exists());
    }

    public function test_only_the_invoices_own_guardian_can_pay_it(): void
    {
        $other = User::where('email', 'guardian@example.com')->firstOrFail();
        $details = ['method' => 'card', 'amount' => '100', 'card_type' => 'debit', 'card_number' => '4242424242424242', 'card_expiry' => '12/30', 'card_cvv' => '123'];

        $this->actingAs($other)->post(route('invoices.pay', $this->invoice), $details)->assertNotFound();
        $this->actingAs(User::where('email', 'admin@example.com')->first())->post(route('invoices.pay', $this->invoice), $details)->assertForbidden();

        $this->actingAs($this->guardian)->post(route('invoices.pay', $this->invoice), ['method' => 'bkash', 'amount' => '100', 'mobile' => '01712345678']);
        $attempt = PaymentAttempt::firstOrFail();
        $this->actingAs($other)->get(route('payment-attempts.show', $attempt))->assertNotFound();
        $this->actingAs($other)->post(route('payment-attempts.confirm', $attempt), ['code' => session('sandbox_code'), 'pin' => '12345'])->assertNotFound();
        $this->assertSame(0, $this->invoice->payments()->count());
    }

    public function test_the_pay_form_is_for_guardians_and_the_record_form_for_the_admin(): void
    {
        $this->actingAs($this->guardian)->get(route('invoices.show', $this->invoice))
            ->assertSee('Pay online')->assertSee('Visa / Mastercard')->assertDontSee('Record a payment');

        $this->actingAs(User::where('email', 'admin@example.com')->first())->get(route('invoices.show', $this->invoice))
            ->assertSee('Record a payment')->assertDontSee('Pay online');
    }

    public function test_the_sandbox_gateway_is_refused_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->expectException(RuntimeException::class);
        $this->app->make(PaymentGateway::class);
    }
}
