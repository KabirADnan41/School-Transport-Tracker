<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Student;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The unpaid-fee reminder banner guardians see at the top of every page. */
class DuesBannerTest extends TestCase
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

    public function test_guardians_see_an_unpaid_fee_reminder_on_every_page_until_it_is_paid(): void
    {
        $this->actingAs($this->guardian)->get(route('dashboard'))
            ->assertSee('Unpaid transport fees')->assertSee('Nabil Islam')->assertSee('days overdue')->assertSee('Pay now</a>', false);

        $this->actingAs($this->guardian)->get(route('invoices.show', $this->invoice))->assertSee('Unpaid transport fees')->assertDontSee('invoices/'.$this->invoice->id.'" class="rounded-lg bg-gray-900', false); // no link back to the invoice being viewed

        $this->actingAs(User::where('email', 'admin@example.com')->first())->get(route('dashboard'))->assertDontSee('Unpaid transport fees');

        $this->actingAs($this->guardian)->post(route('invoices.pay', $this->invoice), [
            'method' => 'card', 'amount' => '4000', 'card_type' => 'debit', 'card_number' => '4242424242424242', 'card_expiry' => '12/30', 'card_cvv' => '123',
        ]);
        $this->actingAs($this->guardian)->get(route('dashboard'))
            ->assertDontSee('invoices/'.$this->invoice->id.'" class="rounded-lg bg-gray-900', false); // paid, so no longer listed
    }

    public function test_a_second_guardian_of_the_child_sees_the_reminder_too(): void
    {
        $second = User::where('email', 'guardian@example.com')->firstOrFail(); // Arif's parent, also Nabil's
        $second->guardian->students()->attach(Student::where('name', 'Nabil Islam')->firstOrFail());

        $this->actingAs($second)->get(route('dashboard'))->assertSee('Unpaid transport fees')->assertSee('Nabil Islam');
    }
}
