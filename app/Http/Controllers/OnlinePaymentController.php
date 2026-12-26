<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\PaymentAttempt;
use App\Services\OnlinePaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Guardian-only: pay an invoice with bKash, Nagad or a Visa / Mastercard card. */
class OnlinePaymentController extends Controller
{
    public function __construct(private OnlinePaymentService $payments) {}

    public function store(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->authorizeInvoice($request, $invoice);

        // One token per pay form: sending the same form twice (double click, back button) is one payment.
        $token = $request->validate(['request_token' => ['nullable', 'string', 'max:64']])['request_token'] ?? null;

        if ($token && $existing = PaymentAttempt::query()->where('request_token', $token)->where('user_id', $request->user()->id)->first()) {
            return $existing->status === PaymentAttempt::PENDING
                ? redirect()->route('payment-attempts.show', $existing)
                : $this->finished($existing);
        }

        $method = $request->validate(['method' => ['required', 'in:bkash,nagad,card']])['method'];
        $amount = (float) $request->validate(['amount' => ['required', 'numeric', 'min:0.01']])['amount'];

        if ($method === 'card') {
            [$card, $type] = $this->validatedCard($request);
            $attempt = $this->payments->payByCard($invoice, $request->user(), $card, $type, $amount, $token);

            return $this->finished($attempt);
        }

        $number = OnlinePaymentService::normaliseNumber((string) $request->input('mobile'));

        if (! $number) {
            throw ValidationException::withMessages(['mobile' => 'Enter a valid Bangladeshi mobile number, like 01712345678.']);
        }

        [$attempt, $code] = $this->payments->startWallet($invoice, $request->user(), $method, $number, $amount, $token);

        return redirect()->route('payment-attempts.show', $attempt)->with('sandbox_code', $code);
    }

    public function show(Request $request, PaymentAttempt $attempt): View|RedirectResponse
    {
        $this->authorizeAttempt($request, $attempt);

        if ($attempt->status !== PaymentAttempt::PENDING) {
            return $this->finished($attempt);
        }

        return view('payments.confirm', [
            'attempt' => $attempt->load('invoice.student'),
            'expired' => ! $attempt->isPending(),
            'sandbox' => config('transport.billing.gateway.driver') === 'sandbox',
        ]);
    }

    public function confirm(Request $request, PaymentAttempt $attempt): RedirectResponse
    {
        $this->authorizeAttempt($request, $attempt);

        $data = $request->validate(['code' => ['required', 'digits:6'], 'pin' => ['required', 'string', 'max:20']]);
        $attempt = $this->payments->confirmWallet($attempt, $data['code'], $data['pin']);

        return $attempt->status === PaymentAttempt::PENDING
            ? back()->withErrors(['code' => $attempt->failure_reason])
            : $this->finished($attempt);
    }

    public function resend(Request $request, PaymentAttempt $attempt): RedirectResponse
    {
        $this->authorizeAttempt($request, $attempt);
        abort_unless($attempt->status === PaymentAttempt::PENDING, 404);

        return back()->with('sandbox_code', $this->payments->resendWalletCode($attempt))->with('status', 'A new code was sent.');
    }

    private function finished(PaymentAttempt $attempt): RedirectResponse
    {
        $back = redirect()->route('invoices.show', $attempt->invoice_id);

        return $attempt->status === PaymentAttempt::SUCCEEDED
            ? $back->with('status', "Payment of BDT {$attempt->amount} received. Reference {$attempt->gateway_reference}.")
            : $back->withErrors(['payment' => 'Payment failed: '.$attempt->failure_reason]);
    }

    /** @return array{0: array{number: string, expiry: string, cvv: string, name: ?string}, 1: string} */
    private function validatedCard(Request $request): array
    {
        $data = $request->validate([
            'card_type' => ['required', 'in:debit,credit'],
            'card_number' => ['required', 'string'],
            'card_expiry' => ['required', 'regex:/^(0[1-9]|1[0-2])\s*\/\s*\d{2}$/'],
            'card_cvv' => ['required', 'digits:3'],
            'card_name' => ['nullable', 'string', 'max:60'],
        ], ['card_expiry.regex' => 'Enter the expiry as MM/YY.', 'card_cvv.digits' => 'The security code is 3 digits.']);

        $number = preg_replace('/\D+/', '', $data['card_number']);

        if (! preg_match('/^\d{13,19}$/', $number) || ! OnlinePaymentService::passesLuhn($number)
            || OnlinePaymentService::brand($number) === 'Card') {
            throw ValidationException::withMessages(['card_number' => 'Enter a valid Visa or Mastercard number.']);
        }

        [$month, $year] = array_map('intval', preg_split('/\s*\/\s*/', $data['card_expiry']));

        if (CarbonImmutable::create(2000 + $year, $month, 1)->endOfMonth()->isPast()) {
            throw ValidationException::withMessages(['card_expiry' => 'This card has expired.']);
        }

        return [['number' => $number, 'expiry' => $data['card_expiry'], 'cvv' => $data['card_cvv'], 'name' => $data['card_name'] ?? null], $data['card_type']];
    }

    private function authorizeInvoice(Request $request, Invoice $invoice): void
    {
        abort_unless($invoice->isPayableBy($request->user()), 404);
    }

    private function authorizeAttempt(Request $request, PaymentAttempt $attempt): void
    {
        abort_unless($attempt->user_id === $request->user()->id, 404);
    }
}
