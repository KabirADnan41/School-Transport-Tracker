<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Services\BillingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PaymentController extends Controller
{
    public function __construct(private BillingService $billing) {}

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->hasRole(User::ROLE_ADMIN), 403);

        $data = $request->validate([
            'invoice_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'method' => ['required', Rule::in(config('transport.billing.payment_methods'))],
            'transaction_id' => ['nullable', 'string', 'max:100'],
            'paid_at' => ['nullable', 'date', 'before_or_equal:now'],
        ]);

        $invoice = Invoice::query()
            ->where('provider_id', $user->provider_id)
            ->findOrFail($data['invoice_id']);

        $payment = $this->billing->recordPayment($invoice, $data, $user);
        $invoice->refresh();
        $restored = $invoice->student->fresh()->isSuspended() ? '' : ' Service is active.';

        return redirect()
            ->route('invoices.show', $invoice)
            ->with('status', "Payment of BDT {$payment->amount} recorded. Invoice is now {$invoice->status}.{$restored}");
    }

    /** Cancel a payment entered by mistake (admin). It stays on the invoice as history. */
    public function void(Request $request, Payment $payment): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->hasRole(User::ROLE_ADMIN), 403);

        $invoice = Invoice::query()->where('provider_id', $user->provider_id)->findOrFail($payment->invoice_id);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']]);

        $this->billing->voidPayment($payment, $user, $data['reason']);
        $invoice->refresh();

        return redirect()
            ->route('invoices.show', $invoice)
            ->with('status', "Payment of BDT {$payment->amount} cancelled. Invoice is now {$invoice->status} with a balance of BDT {$invoice->balance()}.");
    }
}
