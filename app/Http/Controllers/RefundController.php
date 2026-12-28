<?php

namespace App\Http\Controllers;

use App\Models\PaymentAttempt;
use App\Services\OnlinePaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Online payments the gateway took but the invoice could not take, whose automatic refund also failed
 * (status refund_due). The admin returns the money and records the reference as evidence.
 */
class RefundController extends Controller
{
    public function __construct(private OnlinePaymentService $payments) {}

    public function index(Request $request): View
    {
        $providerId = $request->user()->provider_id;
        $ofProvider = fn () => PaymentAttempt::query()->whereHas('invoice', fn ($q) => $q->where('provider_id', $providerId));

        return view('refunds.index', [
            'due' => $ofProvider()->where('status', PaymentAttempt::REFUND_DUE)->with(['invoice.student', 'user'])->orderBy('id')->get(),
            'done' => $ofProvider()->where('status', PaymentAttempt::REFUNDED)->with(['invoice.student', 'refunder'])->orderByDesc('refunded_at')->limit(20)->get(),
        ]);
    }

    /** Ask the gateway again. */
    public function retry(Request $request, PaymentAttempt $attempt): RedirectResponse
    {
        $this->ownAttempt($request, $attempt);

        $attempt = $this->payments->retryRefund($attempt, $request->user());

        return redirect()->route('refunds.index')->with('status', "Refunded through the gateway (reference {$attempt->refund_reference}).");
    }

    /** The office returned the money outside the system: the reference is required, so a failed refund cannot just be hidden. */
    public function markRefunded(Request $request, PaymentAttempt $attempt): RedirectResponse
    {
        $this->ownAttempt($request, $attempt);

        $data = $request->validate([
            'refund_reference' => ['required', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $attempt = $this->payments->recordRefund($attempt, $request->user(), $data['refund_reference'], $data['notes'] ?? null);

        return redirect()->route('refunds.index')->with('status', "Refund recorded (reference {$attempt->refund_reference}).");
    }

    /** Another provider's attempt does not exist as far as this admin is concerned. */
    private function ownAttempt(Request $request, PaymentAttempt $attempt): void
    {
        abort_unless($attempt->invoice->provider_id === $request->user()->provider_id, 404);
    }
}
