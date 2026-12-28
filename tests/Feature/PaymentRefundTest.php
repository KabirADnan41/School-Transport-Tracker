<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\Provider;
use App\Models\User;
use App\Services\BillingService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** F17: a payment's type is stored, and online payments that could not be refunded are handled by an admin. */
class PaymentRefundTest extends TestCase
{
    use RefreshDatabase;

    private BillingService $billing;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-01 06:00:00'));
        CarbonImmutable::setTestNow(Carbon::now());
        $this->seed();
        $this->billing = app(BillingService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    // Payment type

    public function test_an_office_payment_stays_an_office_payment_when_its_recorder_is_deleted(): void
    {
        $admin = $this->user('admin@example.com');
        $payment = $this->billing->recordPayment($this->unpaidInvoice(), ['amount' => 100, 'method' => 'bkash', 'transaction_id' => 'BK-OFFICE-1'], $admin);
        $this->assertSame(Payment::SOURCE_OFFICE, $payment->source);

        // The recorder's account goes away (the link is nulled), but the payment is still the office's.
        $payment->forceFill(['recorded_by' => null])->save();
        $this->assertFalse($payment->fresh()->isOnline());

        $this->actingAs($admin)->post(route('payments.void', $payment), ['reason' => 'Entered by mistake'])->assertSessionHasNoErrors();
        $this->assertTrue($payment->fresh()->isVoided());
    }

    public function test_an_online_payment_is_marked_online_and_is_refunded_not_cancelled(): void
    {
        $payment = $this->billing->recordPayment($this->unpaidInvoice(), ['amount' => 100, 'method' => 'bkash', 'transaction_id' => 'SBX-1', 'source' => Payment::SOURCE_ONLINE]);
        $this->assertTrue($payment->isOnline());

        $this->actingAs($this->user('admin@example.com'))->post(route('payments.void', $payment), ['reason' => 'Please cancel'])
            ->assertSessionHasErrors('payment');
        $this->assertFalse($payment->fresh()->isVoided());
    }

    // Refund queue

    public function test_a_payment_waiting_for_a_refund_is_listed_for_the_admin_only(): void
    {
        $attempt = $this->refundDue();

        $this->actingAs($this->user('admin@example.com'))->get(route('refunds.index'))->assertOk()
            ->assertSee('Waiting for a refund (1)')->assertSee($attempt->gateway_reference)->assertSee($attempt->invoice->student->name);

        foreach (['dispatcher@example.com', 'guardian@example.com', 'driver@example.com'] as $email) {
            $this->actingAs($this->user($email))->get(route('refunds.index'))->assertForbidden();
            $this->actingAs($this->user($email))->post(route('refunds.mark-refunded', $attempt), ['refund_reference' => 'X'])->assertForbidden();
        }

        auth()->logout();
        $this->get(route('refunds.index'))->assertRedirect(route('login'));
    }

    public function test_another_providers_refund_is_not_reachable(): void
    {
        $attempt = $this->refundDue();
        $other = Provider::create(['name' => 'Other Transport', 'type' => 'school', 'is_active' => true]);
        $stranger = User::create(['provider_id' => $other->id, 'name' => 'Other admin', 'email' => 'other-admin@test.example', 'password' => 'password', 'role' => User::ROLE_ADMIN, 'is_active' => true]);

        $this->actingAs($stranger)->get(route('refunds.index'))->assertOk()->assertDontSee($attempt->gateway_reference);
        $this->actingAs($stranger)->post(route('refunds.mark-refunded', $attempt), ['refund_reference' => 'X'])->assertNotFound();
        $this->actingAs($stranger)->post(route('refunds.retry', $attempt))->assertNotFound();
        $this->assertSame(PaymentAttempt::REFUND_DUE, $attempt->fresh()->status);
    }

    public function test_marking_a_refund_needs_a_reference_records_who_and_when_and_tells_the_payer(): void
    {
        $attempt = $this->refundDue();
        $admin = $this->user('admin@example.com');

        $this->actingAs($admin)->post(route('refunds.mark-refunded', $attempt), ['refund_reference' => ''])->assertSessionHasErrors('refund_reference');
        $this->assertSame(PaymentAttempt::REFUND_DUE, $attempt->fresh()->status);

        $this->actingAs($admin)->post(route('refunds.mark-refunded', $attempt), ['refund_reference' => 'BKASH-REFUND-77', 'notes' => 'Sent from the office wallet'])
            ->assertRedirect(route('refunds.index'));

        $attempt->refresh();
        $this->assertSame(PaymentAttempt::REFUNDED, $attempt->status);
        $this->assertSame('BKASH-REFUND-77', $attempt->refund_reference);
        $this->assertSame($admin->id, $attempt->refunded_by);
        $this->assertNotNull($attempt->refunded_at);
        $this->assertNotNull($attempt->failure_reason); // the record of why it was needed stays
        $this->assertTrue(Notification::where('user_id', $attempt->user_id)->where('type', 'payment_refunded')->exists());

        $this->actingAs($admin)->get(route('refunds.index'))->assertSee('BKASH-REFUND-77')->assertSee('Waiting for a refund (0)');
    }

    public function test_the_same_refund_cannot_be_recorded_twice(): void
    {
        $attempt = $this->refundDue();
        $admin = $this->user('admin@example.com');

        $this->actingAs($admin)->post(route('refunds.mark-refunded', $attempt), ['refund_reference' => 'FIRST']);
        $this->actingAs($admin)->post(route('refunds.mark-refunded', $attempt), ['refund_reference' => 'SECOND'])->assertSessionHasErrors('refund');
        $this->actingAs($admin)->post(route('refunds.retry', $attempt))->assertSessionHasErrors('refund');

        $this->assertSame('FIRST', $attempt->fresh()->refund_reference);
        $this->assertSame(1, Notification::where('type', 'payment_refunded')->count());
    }

    public function test_retrying_the_gateway_refund_settles_it(): void
    {
        $attempt = $this->refundDue();
        $admin = $this->user('admin@example.com');

        $this->actingAs($admin)->post(route('refunds.retry', $attempt))->assertRedirect(route('refunds.index'));

        $attempt->refresh();
        $this->assertSame(PaymentAttempt::REFUNDED, $attempt->status);
        $this->assertStringStartsWith('SBX-REFUND-', $attempt->refund_reference);
        $this->assertSame($admin->id, $attempt->refunded_by);
    }

    private function unpaidInvoice(): Invoice
    {
        return Invoice::where('status', '!=', Invoice::STATUS_PAID)->get()->first(fn (Invoice $i) => (float) $i->balance() > 500);
    }

    private function refundDue(): PaymentAttempt
    {
        $invoice = $this->unpaidInvoice();

        return PaymentAttempt::create([
            'invoice_id' => $invoice->id,
            'user_id' => $this->user('guardian2@example.com')->id,
            'method' => 'bkash',
            'amount' => 500,
            'account' => '017••••5678',
            'status' => PaymentAttempt::REFUND_DUE,
            'gateway_reference' => 'SBX-BKASH-REFUNDME',
            'failure_reason' => 'The invoice changed while you were paying.',
            'expires_at' => now()->addMinutes(10),
            'completed_at' => now(),
        ]);
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }
}
