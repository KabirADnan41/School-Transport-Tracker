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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MonthlyBillingTest extends TestCase
{
    use RefreshDatabase;

    private Provider $provider;

    private BillingService $billing;

    protected function setUp(): void
    {
        parent::setUp();

        // 1 Nov 2026. The seeder bills October; the Islam family has not paid it.
        Carbon::setTestNow(Carbon::parse('2026-11-01 06:00:00'));
        CarbonImmutable::setTestNow(Carbon::now());

        $this->seed();
        $this->provider = Provider::firstOrFail();
        $this->billing = app(BillingService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_generates_one_invoice_per_rider_at_the_route_fee(): void
    {
        $result = $this->billing->generateMonthlyInvoices($this->provider->id, '2026-11');

        $this->assertCount(6, $result['created']);

        $arif = $this->invoice('Arif Ahmed', '2026-11');
        $this->assertSame('3500.00', $arif->amount);
        $this->assertSame('2026-11-10', $arif->due_date->toDateString());
        $this->assertSame(Invoice::STATUS_UNPAID, $arif->status);
        $this->assertSame('4000.00', $this->invoice('Nabil Islam', '2026-11')->amount);

        $this->assertTrue(Notification::where('user_id', $this->user('guardian@example.com')->id)->where('type', 'invoice')->exists());
    }

    public function test_generation_is_idempotent(): void
    {
        $this->billing->generateMonthlyInvoices($this->provider->id, '2026-11');
        $second = $this->billing->generateMonthlyInvoices($this->provider->id, '2026-11');

        $this->assertCount(0, $second['created']);
        $this->assertSame(6, Invoice::where('billing_month', '2026-11')->count());
    }

    public function test_suspended_students_and_students_without_a_guardian_are_not_billed(): void
    {
        $this->student('Nabil Islam')->suspendService();
        $this->student('Arif Ahmed')->guardians()->detach();

        $result = $this->billing->generateMonthlyInvoices($this->provider->id, '2026-11');

        $this->assertCount(4, $result['created']);
        $this->assertNull(Invoice::where('billing_month', '2026-11')->where('student_id', $this->student('Nabil Islam')->id)->first());
        $this->assertNull(Invoice::where('billing_month', '2026-11')->where('student_id', $this->student('Arif Ahmed')->id)->first());
    }

    public function test_rejects_an_invalid_month(): void
    {
        $this->expectException(ValidationException::class);

        $this->billing->generateMonthlyInvoices($this->provider->id, '2026-13');
    }

    public function test_partial_then_full_payment_updates_the_status(): void
    {
        $this->billing->generateMonthlyInvoices($this->provider->id, '2026-11');
        $invoice = $this->invoice('Arif Ahmed', '2026-11');

        $this->billing->recordPayment($invoice, ['amount' => 1000, 'method' => 'cash']);
        $this->assertSame(Invoice::STATUS_PARTIAL, $invoice->fresh()->status);
        $this->assertSame('2500.00', $invoice->fresh()->balance());

        $this->billing->recordPayment($invoice, ['amount' => 2500, 'method' => 'bkash', 'transaction_id' => 'BK123']);
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_cannot_pay_more_than_the_balance(): void
    {
        $this->billing->generateMonthlyInvoices($this->provider->id, '2026-11');
        $invoice = $this->invoice('Arif Ahmed', '2026-11');

        try {
            $this->billing->recordPayment($invoice, ['amount' => 3500.01, 'method' => 'cash']);
            $this->fail('Overpayment was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }

        $this->assertSame(0, $invoice->payments()->count());
    }

    public function test_overdue_invoices_within_the_grace_period_do_not_suspend(): void
    {
        // October fees were due 10 Oct; on 16 Oct they are 6 days late, one day short of the 7-day deadline.
        $result = $this->billing->enforceOverdueSuspensions($this->provider->id, CarbonImmutable::parse('2026-10-16'));

        $this->assertSame(Invoice::STATUS_OVERDUE, $this->invoice('Nabil Islam', '2026-10')->status);
        $this->assertSame([], $result['suspended']);
        $this->assertFalse($this->student('Nabil Islam')->isSuspended());
    }

    public function test_suspends_students_past_the_grace_period_and_notifies_the_guardian(): void
    {
        // 1 Nov: October fees are 22 days late.
        $result = $this->billing->enforceOverdueSuspensions($this->provider->id);

        $this->assertEqualsCanonicalizing(['Nabil Islam', 'Ishraq Chowdhury', 'Rumana Islam'], $result['suspended']);
        $this->assertTrue($this->student('Rumana Islam')->isSuspended()); // partly paid still counts
        $this->assertFalse($this->student('Arif Ahmed')->isSuspended());   // paid on time

        $notices = Notification::where('user_id', $this->user('guardian2@example.com')->id)->where('type', 'service_suspended')->pluck('body');
        $this->assertCount(3, $notices);
        $this->assertTrue($notices->contains(fn ($body) => str_contains($body, 'Nabil Islam') && str_contains($body, 'BDT 4,000.00')));
        $this->assertTrue($notices->contains(fn ($body) => str_contains($body, 'Rumana Islam') && str_contains($body, 'BDT 2,000.00')));
    }

    public function test_paying_off_the_overdue_invoice_restores_service_immediately(): void
    {
        $this->billing->enforceOverdueSuspensions($this->provider->id);
        $invoice = $this->invoice('Rumana Islam', '2026-10');
        $this->assertTrue($this->student('Rumana Islam')->isSuspended());

        $this->billing->recordPayment($invoice, ['amount' => $invoice->balance(), 'method' => 'nagad', 'transaction_id' => 'NG-1']);

        $this->assertFalse($this->student('Rumana Islam')->isSuspended());
        $this->assertTrue(Notification::where('user_id', $this->user('guardian2@example.com')->id)->where('type', 'service_restored')->exists());
    }

    public function test_admin_generates_invoices_records_payments_and_runs_the_check_in_the_browser(): void
    {
        $admin = $this->user('admin@example.com');

        $this->actingAs($admin)->post(route('invoices.store'), ['month' => '2026-11'])
            ->assertRedirect(route('invoices.index', ['month' => '2026-11']))
            ->assertSessionHas('status', '6 invoice(s) created for 2026-11.');

        $this->actingAs($admin)->get(route('invoices.index', ['month' => '2026-11']))->assertOk()->assertSee('Arif Ahmed');

        $this->actingAs($admin)->post(route('dues.enforce'))->assertSessionHas('status');
        $this->actingAs($admin)->get(route('dues.index'))->assertOk()->assertSee('Nabil Islam')->assertSee('Suspended');

        $invoice = $this->invoice('Nabil Islam', '2026-10');
        $this->actingAs($admin)->get(route('invoices.show', $invoice))->assertOk()->assertSee('Record a payment');

        $this->actingAs($admin)
            ->post(route('payments.store'), ['invoice_id' => $invoice->id, 'amount' => '4000', 'method' => 'bkash', 'transaction_id' => 'BK999'])
            ->assertRedirect(route('invoices.show', $invoice))
            ->assertSessionHas('status', fn ($message) => str_contains($message, 'now paid'));

        $this->assertFalse($this->student('Nabil Islam')->isSuspended());
    }

    public function test_guardians_see_only_their_own_invoices(): void
    {
        $tanvir = $this->user('guardian@example.com');

        $this->actingAs($tanvir)->get(route('invoices.index'))->assertOk()->assertSee('Arif Ahmed')->assertDontSee('Nabil Islam');
        $this->actingAs($tanvir)->get(route('invoices.show', $this->invoice('Arif Ahmed', '2026-10')))->assertOk()->assertDontSee('Record a payment');
        $this->actingAs($tanvir)->get(route('invoices.show', $this->invoice('Nabil Islam', '2026-10')))->assertNotFound();
        $this->actingAs($tanvir)->post(route('payments.store'), ['invoice_id' => 1, 'amount' => 1, 'method' => 'cash'])->assertForbidden();
    }

    public function test_other_roles_cannot_open_billing_pages(): void
    {
        $dispatcher = $this->user('dispatcher@example.com');

        $this->actingAs($dispatcher)->get(route('invoices.index'))->assertForbidden();
        $this->actingAs($dispatcher)->get(route('dues.index'))->assertForbidden();
        $this->actingAs($dispatcher)->post(route('dues.enforce'))->assertForbidden();
    }

    public function test_every_method_except_cash_needs_a_transaction_id_and_ids_are_not_reused(): void
    {
        $this->billing->generateMonthlyInvoices($this->provider->id, '2026-11');
        $arif = $this->invoice('Arif Ahmed', '2026-11');
        $nabil = $this->invoice('Nabil Islam', '2026-11');
        $admin = $this->user('admin@example.com');
        $pay = fn (Invoice $i, array $extra) => $this->actingAs($admin)->post(route('payments.store'), ['invoice_id' => $i->id, 'amount' => 100] + $extra);

        $pay($arif, ['method' => 'bkash'])->assertSessionHasErrors(['transaction_id' => 'Enter the bKash transaction ID.']);
        $pay($arif, ['method' => 'bkash', 'transaction_id' => '   '])->assertSessionHasErrors('transaction_id');
        $this->assertSame(0, $arif->payments()->count());

        $pay($arif, ['method' => 'bkash', 'transaction_id' => ' trx777 '])->assertSessionHasNoErrors();
        $this->assertSame('trx777', $arif->payments()->firstOrFail()->transaction_id); // trimmed

        // The same ID, even in another case, cannot count against a second invoice.
        $pay($nabil, ['method' => 'bkash', 'transaction_id' => 'TRX777'])->assertSessionHasErrors('transaction_id');
        $pay($nabil, ['method' => 'nagad', 'transaction_id' => 'Trx777'])->assertSessionHasErrors('transaction_id');
        $this->assertSame(0, $nabil->payments()->count());

        // Cash needs no ID and never stores one.
        $pay($nabil, ['method' => 'cash', 'transaction_id' => 'ignored'])->assertSessionHasNoErrors();
        $this->assertNull($nabil->payments()->firstOrFail()->transaction_id);
    }

    public function test_guardians_get_reminders_before_and_after_the_due_date_but_only_once_a_day(): void
    {
        $islam = $this->user('guardian2@example.com');
        $arifGuardian = $this->user('guardian@example.com');
        $reminders = fn ($user) => Notification::where('user_id', $user->id)->where('type', 'payment_reminder')->orderBy('id')->pluck('body');
        $at = fn (string $day) => tap(Carbon::parse("{$day} 08:00:00"), function ($t) { Carbon::setTestNow($t); CarbonImmutable::setTestNow($t); });

        // October invoices were due on 10 Oct. Arif's is paid; Nabil's is unpaid and Rumana's is half paid.
        $at('2026-10-07');
        $this->assertSame(3, $this->billing->sendDueReminders($this->provider->id));      // 3 days before
        $this->assertTrue($reminders($islam)->contains(fn ($b) => str_contains($b, 'Nabil Islam') && str_contains($b, 'due on 10 Oct 2026 (in 3 days)')));
        $this->assertTrue($reminders($islam)->contains(fn ($b) => str_contains($b, 'BDT 2,000.00'))); // Rumana: only the balance
        $this->assertCount(0, $reminders($arifGuardian));                                   // paid in full

        $this->assertSame(0, $this->billing->sendDueReminders($this->provider->id));      // same day again: nothing new
        $at('2026-10-08');
        $this->assertSame(0, $this->billing->sendDueReminders($this->provider->id));      // an ordinary day: nothing

        $at('2026-10-10');
        $this->assertSame(3, $this->billing->sendDueReminders($this->provider->id));      // due today
        $at('2026-10-13');
        $this->assertSame(3, $this->billing->sendDueReminders($this->provider->id));      // 3 days late
        $this->assertTrue($reminders($islam)->contains(fn ($b) => str_contains($b, '3 days overdue')));

        $at('2026-10-16');                                                                   // 6 days late: the day before suspension
        $this->assertSame(3, $this->billing->sendDueReminders($this->provider->id));
        $this->assertTrue($reminders($islam)->contains(fn ($b) => str_contains($b, 'suspended tomorrow')));

    }

    public function test_reminders_skip_paid_and_suspended_children(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-13 08:00:00'));
        CarbonImmutable::setTestNow(Carbon::now());

        $this->billing->recordPayment($this->invoice('Nabil Islam', '2026-10'), ['amount' => 4000, 'method' => 'cash']);
        $this->student('Ishraq Chowdhury')->suspendService();

        $this->assertSame(1, $this->billing->sendDueReminders($this->provider->id)); // only Rumana still owes and is riding
    }

    public function test_the_reminder_command_runs_for_every_provider(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-13 08:00:00'));
        CarbonImmutable::setTestNow(Carbon::now());

        $this->artisan('billing:send-reminders')->expectsOutputToContain('3 reminder(s) sent.')->assertSuccessful();
    }

    public function test_suspended_students_are_off_the_trip_roster_and_named_in_a_note(): void
    {
        $this->billing->enforceOverdueSuspensions($this->provider->id);
        $trips = app(\App\Services\TripService::class);
        $trips->generateDailyTrips($this->provider->id, today());
        $trip = \App\Models\Trip::query()->whereHas('route.students', fn ($q) => $q->where('name', 'Rumana Islam'))->firstOrFail();

        $page = $this->actingAs($this->user('dispatcher@example.com'))->get(route('trips.show', $trip))->assertOk();

        $page->assertSee('Not on this trip: service suspended for unpaid dues');
        $page->assertSee('Rumana Islam');           // named in the note
        $page->assertDontSee('do not board');       // no longer shown as a rider
        $this->assertTrue($page->viewData('roster')->flatten()->doesntContain(fn ($s) => $s->name === 'Rumana Islam'));
        $this->assertTrue($page->viewData('roster')->flatten()->isNotEmpty());
    }

    private function invoice(string $studentName, string $month): Invoice
    {
        return Invoice::where('student_id', $this->student($studentName)->id)->where('billing_month', $month)->firstOrFail();
    }

    private function student(string $name): Student
    {
        return Student::where('name', $name)->firstOrFail();
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }
}
