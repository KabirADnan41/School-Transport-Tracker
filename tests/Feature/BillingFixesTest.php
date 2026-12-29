<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Notification;
use App\Models\Provider;
use App\Models\Student;
use App\Models\User;
use App\Services\BillingService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Fixes found when F17 / F18 and online payments were reviewed. */
class BillingFixesTest extends TestCase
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

    // Billing a month

    public function test_only_this_month_or_last_month_can_be_billed(): void
    {
        foreach (['2020-01', '2026-09', '2026-12', '2030-01'] as $month) {
            try {
                $this->billing->generateMonthlyInvoices($this->provider->id, $month);
                $this->fail("{$month} was accepted.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('month', $e->errors());
            }
        }

        $this->assertSame(0, Invoice::whereIn('billing_month', ['2020-01', '2026-09', '2026-12', '2030-01'])->count());
        $this->assertSame(6, count($this->billing->generateMonthlyInvoices($this->provider->id, '2026-11')['created']));

        // In the browser it is a normal form error.
        $this->actingAs($this->user('admin@example.com'))->post(route('invoices.store'), ['month' => '2020-01'])->assertSessionHasErrors('month');
        $this->assertSame(0, Invoice::where('billing_month', '2020-01')->count());
    }

    public function test_invoices_billed_after_their_due_day_get_a_fresh_due_date_and_no_instant_suspension(): void
    {
        \App\Models\Payment::query()->delete();
        Invoice::query()->delete();

        // 20 Nov: the November fee should have been due on the 10th. Families must still get time to pay it.
        $this->at('2026-11-20 06:00:00');
        $this->assertSame(6, count($this->billing->generateMonthlyInvoices($this->provider->id, '2026-11')['created']));
        $this->assertSame('2026-11-27', $this->invoice('Arif Ahmed', '2026-11')->due_date->toDateString());

        $this->at('2026-11-20 07:00:00');
        $this->assertSame([], $this->billing->enforceOverdueSuspensions($this->provider->id)['suspended']);

        // Warned three days before the new due date, as for any other invoice.
        $this->at('2026-11-24 08:00:00');
        $this->assertSame(6, $this->billing->sendDueReminders($this->provider->id));

        // An invoice that is not late keeps the normal due day.
        $this->at('2026-12-01 06:00:00');
        $this->billing->generateMonthlyInvoices($this->provider->id, '2026-12');
        $this->assertSame('2026-12-10', $this->invoice('Arif Ahmed', '2026-12')->due_date->toDateString());

        // Suspension only comes after the grace period from the new due date (27 Nov + 7 days).
        $this->at('2026-12-03 07:00:00');
        $this->assertSame([], $this->billing->enforceOverdueSuspensions($this->provider->id)['suspended']);
        $this->at('2026-12-04 07:00:00');
        $this->assertCount(6, $this->billing->enforceOverdueSuspensions($this->provider->id)['suspended']);
    }

    // Reminders

    public function test_a_reminder_a_missed_day_is_made_up_the_next_time_the_job_runs(): void
    {
        // The job did not run from 7 to 12 Oct. Fees were due 10 Oct, so on the 13th they are 3 days late.
        $this->at('2026-10-13 08:00:00');
        $this->assertSame(3, $this->billing->sendDueReminders($this->provider->id));
        $this->assertTrue(Notification::where('type', 'payment_reminder')->where('body', 'like', '%3 days overdue%')->exists());
        $this->assertSame(0, $this->billing->sendDueReminders($this->provider->id)); // not repeated

        $this->at('2026-10-16 08:00:00'); // a day the job misses would still be caught by the final warning
        $this->assertSame(3, $this->billing->sendDueReminders($this->provider->id));
        $this->assertTrue(Notification::where('body', 'like', '%suspended tomorrow%')->exists());

        // Past the grace period the suspension notice takes over: no more reminders.
        $this->at('2026-10-17 08:00:00');
        $this->assertSame(0, $this->billing->sendDueReminders($this->provider->id));
    }

    public function test_the_final_warning_is_sent_even_if_the_earlier_reminders_were_missed(): void
    {
        $this->at('2026-10-16 08:00:00');
        $this->assertSame(3, $this->billing->sendDueReminders($this->provider->id));
        $this->assertSame(3, Notification::where('type', 'payment_reminder')->where('body', 'like', '%suspended tomorrow%')->count());
    }

    // Suspensions by hand

    public function test_a_suspension_made_by_hand_is_not_lifted_by_the_nightly_check_or_by_payment(): void
    {
        $admin = $this->user('admin@example.com');
        $nabil = $this->student('Nabil Islam');

        $this->actingAs($admin)->put(route('students.update', $nabil), [
            'name' => $nabil->name, 'grade' => $nabil->grade, 'status' => 'suspended', 'route_id' => $nabil->route_id, 'stop_id' => $nabil->stop_id,
        ])->assertRedirect();
        $this->assertTrue($nabil->fresh()->isSuspendedByHand());

        $this->billing->recordPayment($this->invoice('Nabil Islam', '2026-10'), ['amount' => 4000, 'method' => 'cash']);
        $this->assertTrue($nabil->fresh()->isSuspended(), 'payment must not lift a manual suspension');

        $this->at('2026-11-20 07:00:00');
        $result = $this->billing->enforceOverdueSuspensions($this->provider->id);
        $this->assertNotContains('Nabil Islam', $result['restored']);
        $this->assertTrue($nabil->fresh()->isSuspended());

        // Choosing Active again clears it.
        $this->actingAs($admin)->put(route('students.update', $nabil), [
            'name' => $nabil->name, 'grade' => $nabil->grade, 'status' => 'active', 'route_id' => $nabil->route_id, 'stop_id' => $nabil->stop_id,
        ]);
        $this->assertFalse($nabil->fresh()->isSuspended());
        $this->assertNull($nabil->fresh()->suspension_source);
    }

    public function test_a_suspension_for_unpaid_fees_is_still_lifted_by_payment(): void
    {
        $this->billing->enforceOverdueSuspensions($this->provider->id);
        $nabil = $this->student('Nabil Islam');
        $this->assertSame('dues', $nabil->suspension_source);

        $this->billing->recordPayment($this->invoice('Nabil Islam', '2026-10'), ['amount' => 4000, 'method' => 'cash']);

        $this->assertFalse($nabil->fresh()->isSuspended());
        $this->assertNull($nabil->fresh()->suspension_source);
    }

    // Two guardians

    public function test_every_guardian_of_the_child_is_notified_and_can_see_the_invoice(): void
    {
        $second = $this->user('guardian@example.com'); // Arif's parent, now also Nabil's
        $second->guardian->students()->attach($this->student('Nabil Islam'));
        $invoice = $this->invoice('Nabil Islam', '2026-10');

        $this->at('2026-10-13 08:00:00');
        $this->billing->sendDueReminders($this->provider->id);
        $this->assertTrue(Notification::where('user_id', $second->id)->where('type', 'payment_reminder')->where('body', 'like', '%Nabil Islam%')->exists());
        $this->assertTrue(Notification::where('user_id', $this->user('guardian2@example.com')->id)->where('type', 'payment_reminder')->where('body', 'like', '%Nabil Islam%')->exists());

        $this->actingAs($second)->get(route('invoices.show', $invoice))->assertOk();
        $this->actingAs($second)->get(route('invoices.index'))->assertSee('Nabil Islam');

        // A guardian of other children still cannot.
        $stranger = User::factory()->create(['role' => User::ROLE_GUARDIAN, 'provider_id' => $this->provider->id]);
        $this->actingAs($stranger)->get(route('invoices.show', $invoice))->assertNotFound();
    }

    // Cancelling a payment

    public function test_the_admin_can_cancel_a_wrong_payment_and_enter_it_again(): void
    {
        $admin = $this->user('admin@example.com');
        $invoice = $this->invoice('Nabil Islam', '2026-10');
        $payment = $this->billing->recordPayment($invoice, ['amount' => 4000, 'method' => 'bkash', 'transaction_id' => 'BK-WRONG'], $admin);
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);

        $this->actingAs($admin)->post(route('payments.void', $payment), ['reason' => 'Typed the wrong invoice'])
            ->assertRedirect(route('invoices.show', $invoice))->assertSessionHas('status');

        $this->assertTrue($payment->fresh()->isVoided());
        $this->assertSame($admin->id, $payment->fresh()->voided_by);
        $this->assertSame('4000.00', $invoice->fresh()->balance());
        $this->assertSame(Invoice::STATUS_OVERDUE, $invoice->fresh()->status);
        $this->assertTrue(Notification::where('user_id', $this->user('guardian2@example.com')->id)->where('type', 'payment_voided')->exists());

        // It stays in the history, struck through, and its ID can be used again.
        $this->actingAs($admin)->get(route('invoices.show', $invoice))->assertSee('BK-WRONG')->assertSee('Typed the wrong invoice')->assertSee('line-through', false);
        $this->billing->recordPayment($invoice, ['amount' => 4000, 'method' => 'bkash', 'transaction_id' => 'bk-wrong'], $admin);
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_a_cancelled_payment_needs_a_reason_and_cannot_be_cancelled_twice_or_by_others(): void
    {
        $admin = $this->user('admin@example.com');
        $invoice = $this->invoice('Nabil Islam', '2026-10');
        $payment = $this->billing->recordPayment($invoice, ['amount' => 100, 'method' => 'cash'], $admin);

        $this->actingAs($admin)->post(route('payments.void', $payment), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($this->user('guardian2@example.com'))->post(route('payments.void', $payment), ['reason' => 'no'])->assertForbidden();

        $this->actingAs($admin)->post(route('payments.void', $payment), ['reason' => 'Entered twice']);
        $this->actingAs($admin)->post(route('payments.void', $payment), ['reason' => 'Entered twice'])->assertSessionHasErrors('payment');
    }

    public function test_the_database_refuses_the_same_transaction_id_twice(): void
    {
        $invoice = $this->invoice('Nabil Islam', '2026-10');
        $row = ['invoice_id' => $invoice->id, 'amount' => 10, 'method' => 'bkash', 'transaction_id' => 'BK1', 'transaction_key' => 'bk1', 'paid_at' => now(), 'created_at' => now(), 'updated_at' => now()];

        DB::table('payments')->insert($row);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('payments')->insert($row);
    }

    // Online payments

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

    // The 7-day deadline

    public function test_service_is_suspended_exactly_7_days_after_the_due_date(): void
    {
        $this->at('2026-10-16 07:00:00'); // fees were due 10 Oct: 6 days late
        $this->assertSame([], $this->billing->enforceOverdueSuspensions($this->provider->id)['suspended']);

        $this->at('2026-10-17 07:00:00'); // 7 days late
        $suspended = $this->billing->enforceOverdueSuspensions($this->provider->id)['suspended'];
        $this->assertEqualsCanonicalizing(['Nabil Islam', 'Ishraq Chowdhury', 'Rumana Islam'], $suspended);
    }

    public function test_a_suspended_child_gets_no_more_invoices_reminders_or_notices(): void
    {
        $nabil = $this->student('Nabil Islam');
        $this->at('2026-10-17 07:00:00');
        $this->billing->enforceOverdueSuspensions($this->provider->id);
        $this->assertTrue($nabil->fresh()->isSuspended());
        $before = Notification::where('student_id', $nabil->id)->count();

        $this->at('2026-11-01 06:00:00');
        $result = $this->billing->generateMonthlyInvoices($this->provider->id, '2026-11');
        $this->assertNull(Invoice::where('student_id', $nabil->id)->where('billing_month', '2026-11')->first());
        $this->assertTrue(collect($result['skipped'])->contains(fn ($m) => str_contains($m, 'Nabil Islam') && str_contains($m, 'suspended')));

        $this->at('2026-11-07 08:00:00'); // days later, still unpaid
        $this->billing->sendDueReminders($this->provider->id);
        $this->billing->enforceOverdueSuspensions($this->provider->id);

        $this->assertSame($before, Notification::where('student_id', $nabil->id)->count());
    }

    public function test_paying_lifts_the_suspension_and_removes_the_old_billing_notices(): void
    {
        $nabil = $this->student('Nabil Islam');
        $rumana = $this->student('Rumana Islam');
        $guardian = $this->user('guardian2@example.com');

        $this->at('2026-10-13 08:00:00');
        $this->billing->sendDueReminders($this->provider->id);
        $this->at('2026-10-17 07:00:00');
        $this->billing->enforceOverdueSuspensions($this->provider->id);

        $mine = fn ($student, $type) => Notification::where('user_id', $guardian->id)->where('student_id', $student->id)->where('type', $type);
        $this->assertTrue($mine($nabil, 'service_suspended')->exists());
        $this->assertTrue($mine($nabil, 'payment_reminder')->exists());

        $this->billing->recordPayment($this->invoice('Nabil Islam', '2026-10'), ['amount' => 4000, 'method' => 'cash']);

        $this->assertFalse($nabil->fresh()->isSuspended());
        $this->assertFalse($mine($nabil, 'service_suspended')->exists());
        $this->assertFalse($mine($nabil, 'payment_reminder')->exists());
        $this->assertTrue($mine($nabil, 'service_restored')->exists()); // the confirmation stays

        // Rumana still owes: her suspension notice and reminders stay.
        $this->assertTrue($rumana->fresh()->isSuspended());
        $this->assertTrue($mine($rumana, 'service_suspended')->exists());
        $this->assertTrue($mine($rumana, 'payment_reminder')->exists());
    }
}
