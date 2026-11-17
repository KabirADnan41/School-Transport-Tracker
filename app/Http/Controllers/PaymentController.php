<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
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
}
