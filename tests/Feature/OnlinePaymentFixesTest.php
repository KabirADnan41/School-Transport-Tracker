<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Notification;
use App\Models\PaymentAttempt;
use App\Models\Provider;
use App\Models\Student;
use App\Models\User;
use App\Services\BillingService;
use App\Services\Gateways\GatewayResult;
use App\Services\Gateways\PaymentGateway;
use App\Services\Gateways\SandboxGateway;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/** Fixes found when online payments were reviewed: PIN tries, double submits, refunds, the stored wallet number. */
class OnlinePaymentFixesTest extends TestCase
{
    use RefreshDatabase;

    private BillingService $billing;

    private Provider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->at('2026-11-01 06:00:00');
        $this->seed();
        $this->billing = app(BillingService::class);
        $this->provider = Provider::firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_asking_for_a_new_code_does_not_give_more_pin_guesses(): void
    {
        $guardian = $this->user('guardian2@example.com');
        $this->actingAs($guardian)->post(route('invoices.pay', $this->invoice('Nabil Islam', '2026-10')), ['method' => 'bkash', 'amount' => '1000', 'mobile' => '01712345678']);
        $attempt = PaymentAttempt::firstOrFail();
        $code = session('sandbox_code');

        $this->actingAs($guardian)->post(route('payment-attempts.confirm', $attempt), ['code' => $code, 'pin' => '00000']);
        $this->actingAs($guardian)->post(route('payment-attempts.confirm', $attempt), ['code' => $code, 'pin' => '00001']);
        $this->actingAs($guardian)->post(route('payment-attempts.resend', $attempt));
        $this->assertSame(2, $attempt->fresh()->tries, 'the tries already used stay used');

        $this->actingAs($guardian)->post(route('payment-attempts.confirm', $attempt), ['code' => session('sandbox_code'), 'pin' => '00002']);
        $this->assertSame(PaymentAttempt::FAILED, $attempt->fresh()->status);
    }

    public function test_only_a_few_codes_can_be_sent_for_one_payment(): void
    {
        $guardian = $this->user('guardian2@example.com');
        $this->actingAs($guardian)->post(route('invoices.pay', $this->invoice('Nabil Islam', '2026-10')), ['method' => 'nagad', 'amount' => '1000', 'mobile' => '01812345678']);
        $attempt = PaymentAttempt::firstOrFail();

        foreach (range(1, 3) as $ignored) {
            $this->actingAs($guardian)->post(route('payment-attempts.resend', $attempt))->assertSessionHasNoErrors();
        }

        $this->actingAs($guardian)->post(route('payment-attempts.resend', $attempt))->assertSessionHasErrors('code');
    }

    public function test_confirming_twice_does_not_change_or_repeat_a_finished_payment(): void
    {
        $guardian = $this->user('guardian2@example.com');
        $invoice = $this->invoice('Nabil Islam', '2026-10');
        $this->actingAs($guardian)->post(route('invoices.pay', $invoice), ['method' => 'bkash', 'amount' => '1000', 'mobile' => '01712345678']);
        $attempt = PaymentAttempt::firstOrFail();
        $code = session('sandbox_code');

        $this->actingAs($guardian)->post(route('payment-attempts.confirm', $attempt), ['code' => $code, 'pin' => '12345']);
        $this->actingAs($guardian)->post(route('payment-attempts.confirm', $attempt), ['code' => $code, 'pin' => '12345'])->assertRedirect(route('invoices.show', $invoice));

        $this->assertSame(PaymentAttempt::SUCCEEDED, $attempt->fresh()->status);
        $this->assertNull($attempt->fresh()->failure_reason);
        $this->assertSame(1, $invoice->payments()->count());
    }

    public function test_sending_the_same_pay_form_twice_charges_once(): void
    {
        $guardian = $this->user('guardian2@example.com');
        $invoice = $this->invoice('Nabil Islam', '2026-10');
        $form = ['request_token' => 'form-123', 'method' => 'card', 'amount' => '1000', 'card_type' => 'debit', 'card_number' => '4242424242424242', 'card_expiry' => '12/30', 'card_cvv' => '123'];

        $this->actingAs($guardian)->post(route('invoices.pay', $invoice), $form)->assertSessionHas('status');
        $this->actingAs($guardian)->post(route('invoices.pay', $invoice), $form)->assertRedirect(route('invoices.show', $invoice));

        $this->assertSame(1, PaymentAttempt::count());
        $this->assertSame(1, $invoice->payments()->count());
        $this->assertSame('3000.00', $invoice->fresh()->balance());
    }

    public function test_the_wallet_number_is_kept_encrypted_for_resending_and_cleared_when_done(): void
    {
        $sent = new \ArrayObject;
        $this->app->bind(PaymentGateway::class, fn () => new class($sent) extends SandboxGateway {
            public function __construct(private \ArrayObject $sent) {}

            public function sendWalletCode($attempt, string $number): ?string
            {
                $this->sent[] = $number;

                return parent::sendWalletCode($attempt, $number);
            }
        });

        $guardian = $this->user('guardian2@example.com');
        $this->actingAs($guardian)->post(route('invoices.pay', $this->invoice('Nabil Islam', '2026-10')), ['method' => 'bkash', 'amount' => '1000', 'mobile' => '+880 1712-345678']);
        $attempt = PaymentAttempt::firstOrFail();
        $this->actingAs($guardian)->post(route('payment-attempts.resend', $attempt));

        $this->assertSame(['01712345678', '01712345678'], $sent->getArrayCopy()); // the real number, not the masked one
        $this->assertNotSame('01712345678', DB::table('payment_attempts')->value('wallet_number'));
        $this->assertSame('017••••5678', $attempt->fresh()->account);

        $this->actingAs($guardian)->post(route('payment-attempts.confirm', $attempt), ['code' => session('sandbox_code'), 'pin' => '12345']);
        $this->assertNull(DB::table('payment_attempts')->value('wallet_number'));
    }

    public function test_money_taken_for_an_invoice_that_changed_is_refunded(): void
    {
        $invoice = $this->invoice('Nabil Islam', '2026-10');
        $billing = $this->billing;

        // While the card is being charged, the office records the full fee in cash.
        $this->app->bind(PaymentGateway::class, fn () => new class($invoice, $billing) extends SandboxGateway {
            public function __construct(private Invoice $invoice, private BillingService $billing) {}

            public function chargeCard($attempt, array $card): GatewayResult
            {
                $this->billing->recordPayment($this->invoice, ['amount' => 4000, 'method' => 'cash']);

                return parent::chargeCard($attempt, $card);
            }
        });

        $this->actingAs($this->user('guardian2@example.com'))->post(route('invoices.pay', $invoice), [
            'method' => 'card', 'amount' => '4000', 'card_type' => 'debit', 'card_number' => '4242424242424242', 'card_expiry' => '12/30', 'card_cvv' => '123',
        ])->assertSessionHasErrors('payment');

        $attempt = PaymentAttempt::firstOrFail();
        $this->assertSame(PaymentAttempt::FAILED, $attempt->status);
        $this->assertStringStartsWith('SBX-REFUND-', $attempt->refund_reference);
        $this->assertStringContainsString('Your money was returned', $attempt->failure_reason);
        $this->assertSame(1, $invoice->payments()->count()); // only the cash payment counts
    }

    public function test_if_the_refund_fails_the_office_is_told_to_refund_by_hand(): void
    {
        $invoice = $this->invoice('Nabil Islam', '2026-10');
        $billing = $this->billing;

        $this->app->bind(PaymentGateway::class, fn () => new class($invoice, $billing) extends SandboxGateway {
            public function __construct(private Invoice $invoice, private BillingService $billing) {}

            public function chargeCard($attempt, array $card): GatewayResult
            {
                $this->billing->recordPayment($this->invoice, ['amount' => 4000, 'method' => 'cash']);

                return parent::chargeCard($attempt, $card);
            }

            public function refund($attempt, string $reference): GatewayResult
            {
                throw new RuntimeException('gateway down');
            }
        });

        $this->actingAs($this->user('guardian2@example.com'))->post(route('invoices.pay', $invoice), [
            'method' => 'card', 'amount' => '4000', 'card_type' => 'debit', 'card_number' => '4242424242424242', 'card_expiry' => '12/30', 'card_cvv' => '123',
        ])->assertSessionHasErrors('payment');

        $attempt = PaymentAttempt::firstOrFail();
        $this->assertSame(PaymentAttempt::REFUND_DUE, $attempt->status);
        $this->assertStringStartsWith('SBX-CARD-', $attempt->gateway_reference);
        $this->assertTrue(Notification::where('user_id', $this->user('admin@example.com')->id)->where('type', 'payment_refund_due')->where('body', 'like', '%'.$attempt->gateway_reference.'%')->exists());
    }

    public function test_an_online_payment_cannot_be_cancelled_here(): void
    {
        $guardian = $this->user('guardian2@example.com');
        $invoice = $this->invoice('Nabil Islam', '2026-10');
        $this->actingAs($guardian)->post(route('invoices.pay', $invoice), [
            'method' => 'card', 'amount' => '1000', 'card_type' => 'debit', 'card_number' => '4242424242424242', 'card_expiry' => '12/30', 'card_cvv' => '123',
        ]);
        $payment = $invoice->payments()->firstOrFail();

        $this->actingAs($this->user('admin@example.com'))->post(route('payments.void', $payment), ['reason' => 'Changed my mind'])->assertSessionHasErrors('payment');
        $this->assertFalse($payment->fresh()->isVoided());
    }

    public function test_a_second_guardian_of_the_child_can_pay_the_invoice(): void
    {
        $second = $this->user('guardian@example.com'); // Arif's parent, now also Nabil's
        $second->guardian->students()->attach($this->student('Nabil Islam'));
        $invoice = $this->invoice('Nabil Islam', '2026-10');

        $this->actingAs($second)->post(route('invoices.pay', $invoice), [
            'method' => 'card', 'amount' => '500', 'card_type' => 'debit', 'card_number' => '4242424242424242', 'card_expiry' => '12/30', 'card_cvv' => '123',
        ])->assertSessionHas('status');

        $this->assertSame(1, $invoice->payments()->count());
        $this->assertTrue(Notification::where('user_id', $this->user('guardian2@example.com')->id)->where('type', 'payment_received')->exists()); // the other parent gets the receipt too
    }

    // Helpers

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time));
        CarbonImmutable::setTestNow(Carbon::now());
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function student(string $name): Student
    {
        return Student::where('name', $name)->firstOrFail();
    }

    private function invoice(string $student, string $month): Invoice
    {
        return Invoice::where('student_id', $this->student($student)->id)->where('billing_month', $month)->firstOrFail();
    }
}
