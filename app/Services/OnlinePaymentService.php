<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\User;
use App\Services\Gateways\GatewayResult;
use App\Services\Gateways\PaymentGateway;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A guardian paying an invoice online with bKash, Nagad or a card. The gateway
 * moves the money; an approved payment is then recorded exactly like one the
 * admin types in (BillingService::recordPayment), so the status, suspension
 * and transaction-ID rules stay in one place.
 */
class OnlinePaymentService
{
    public function __construct(
        private PaymentGateway $gateway,
        private BillingService $billing,
        private NotificationService $notifier,
    ) {}

    /** Whether guardians can pay online here: the only gateway is the sandbox, refused in production. */
    public static function available(): bool
    {
        return config('transport.billing.gateway.driver') === 'sandbox' && ! app()->isProduction();
    }

    /**
     * Start a wallet payment: the wallet sends a code to the number.
     *
     * @return array{0: PaymentAttempt, 1: ?string} the attempt and the code if the gateway shows it (sandbox)
     */
    public function startWallet(Invoice $invoice, User $user, string $method, string $number, float $amount, ?string $token = null): array
    {
        $attempt = $this->newAttempt($invoice, $user, $method, $amount, self::maskNumber($number), null, $token);
        $attempt->update(['wallet_number' => $number]); // encrypted, and cleared as soon as the payment ends

        return [$attempt, $this->gateway->sendWalletCode($attempt, $number)];
    }

    /**
     * Send another code. The tries already used stay used, so asking for a new
     * code is not a way to get unlimited guesses at the PIN.
     */
    public function resendWalletCode(PaymentAttempt $attempt): ?string
    {
        if ($attempt->resends >= (int) config('transport.billing.gateway.max_resends')) {
            throw ValidationException::withMessages(['code' => 'No more codes can be sent for this payment. Start the payment again.']);
        }

        $attempt->update(['resends' => $attempt->resends + 1, 'expires_at' => $this->expiry()]);

        return $this->gateway->sendWalletCode($attempt, $attempt->wallet_number ?: $attempt->account);
    }

    /**
     * Idempotent: confirming a payment that already succeeded or failed (a double click,
     * a refresh, the back button) returns it unchanged instead of acting again.
     */
    public function confirmWallet(PaymentAttempt $attempt, string $code, string $pin): PaymentAttempt
    {
        return DB::transaction(function () use ($attempt, $code, $pin) {
            $attempt = PaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);

            if ($attempt->status !== PaymentAttempt::PENDING) {
                return $attempt;
            }

            if (! $attempt->isPending()) {
                return $this->fail($attempt, 'This payment has expired. Start again.');
            }

            $result = $this->gateway->confirmWallet($attempt, $code, $pin);

            if (! $result->approved) {
                $attempt->increment('tries');

                return $attempt->tries >= config('transport.billing.gateway.max_tries')
                    ? $this->fail($attempt, $result->message.' Too many tries.')
                    : $this->remember($attempt, $result->message);
            }

            return $this->settle($attempt, $result);
        });
    }

    /**
     * Charge a card in one step.
     *
     * @param  array{number: string, expiry: string, cvv: string, name: ?string}  $card  digits only in number
     */
    public function payByCard(Invoice $invoice, User $user, array $card, string $cardType, float $amount, ?string $token = null): PaymentAttempt
    {
        $attempt = $this->newAttempt($invoice, $user, 'card', $amount, self::brand($card['number']).' •••• '.substr($card['number'], -4), $cardType, $token);

        return $this->settle($attempt, $this->gateway->chargeCard($attempt, $card));
    }

    private function newAttempt(Invoice $invoice, User $user, string $method, float $amount, string $account, ?string $cardType = null, ?string $token = null): PaymentAttempt
    {
        $amount = round($amount, 2);
        $balance = (float) $invoice->balance();

        $recent = PaymentAttempt::query()
            ->where('invoice_id', $invoice->id)
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now()->subHour())
            ->count();

        if ($recent >= (int) config('transport.billing.gateway.max_attempts_per_hour')) {
            throw ValidationException::withMessages(['payment' => 'Too many payment attempts for this invoice. Try again in an hour or ask the school office.']);
        }

        if ($balance <= 0) {
            throw ValidationException::withMessages(['amount' => 'This invoice is already fully paid.']);
        }

        if ($amount <= 0 || $amount > $balance) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount between 0.01 and the balance of BDT '.number_format($balance, 2).'.']);
        }

        return PaymentAttempt::create([
            'invoice_id' => $invoice->id,
            'user_id' => $user->id,
            'request_token' => $token,
            'method' => $method,
            'amount' => $amount,
            'account' => $account,
            'card_type' => $cardType,
            'expires_at' => $this->expiry(),
        ]);
    }

    /** The gateway approved: record the payment (which also lifts a suspension). */
    private function settle(PaymentAttempt $attempt, GatewayResult $result): PaymentAttempt
    {
        if (! $result->approved) {
            return $this->fail($attempt, $result->message);
        }

        try {
            $payment = $this->billing->recordPayment($attempt->invoice, [
                'amount' => $attempt->amount,
                'method' => $attempt->method,
                'source' => Payment::SOURCE_ONLINE,
                'transaction_id' => $result->reference,
            ]);
        } catch (Throwable $e) {
            // e.g. the office recorded a cash payment while the guardian was paying. The money has already
            // been taken, so give it back instead of leaving it with the gateway.
            $why = $e instanceof ValidationException ? (string) collect($e->errors())->flatten()->first() : 'Something went wrong on our side.';

            return $this->undoCharge($attempt, $result, "The invoice changed while you were paying, so this payment was not applied. {$why}");
        }

        $attempt->update([
            'status' => PaymentAttempt::SUCCEEDED,
            'gateway_reference' => $result->reference,
            'completed_at' => now(),
            'wallet_number' => null,
        ]);

        $this->notifier->send($this->notifier->guardianUsersOf([$attempt->invoice->student]), 'payment_received', 'Payment received',
            "BDT {$payment->amount} paid for {$attempt->invoice->student->name} ({$attempt->account}). Reference {$result->reference}.");

        return $attempt;
    }

    /** The gateway took the money but it could not be applied: refund it, or tell the office to. */
    private function undoCharge(PaymentAttempt $attempt, GatewayResult $charge, string $reason): PaymentAttempt
    {
        try {
            $refund = $this->gateway->refund($attempt, (string) $charge->reference);
        } catch (Throwable) {
            $refund = null;
        }

        if ($refund?->approved) {
            $returned = " Your money was returned (refund {$refund->reference}).";

            $attempt->update([
                'status' => PaymentAttempt::FAILED,
                'gateway_reference' => $charge->reference,
                'refund_reference' => $refund->reference,
                'failure_reason' => Str::limit($reason, 249 - strlen($returned)).$returned,
                'completed_at' => now(),
                'wallet_number' => null,
            ]);

            return $attempt;
        }

        $due = " The money could not be returned automatically. The school office has been told and will refund it (reference {$charge->reference}).";

        $attempt->update([
            'status' => PaymentAttempt::REFUND_DUE,
            'gateway_reference' => $charge->reference,
            'failure_reason' => Str::limit($reason, 249 - strlen($due)).$due,
            'completed_at' => now(),
            'wallet_number' => null,
        ]);

        $this->notifier->send($this->notifier->adminsOf($attempt->invoice->provider_id), 'payment_refund_due', 'Refund needed: online payment not applied',
            "BDT {$attempt->amount} was taken from {$attempt->account} for {$attempt->invoice->student->name} (gateway reference {$charge->reference}) but could not be recorded on the invoice. Refund it through the gateway.");

        return $attempt;
    }

    /**
     * Ask the gateway again to return the money of a payment waiting for a refund.
     *
     * @throws ValidationException when it is not waiting, or the gateway still refuses
     */
    public function retryRefund(PaymentAttempt $attempt, User $by): PaymentAttempt
    {
        return DB::transaction(function () use ($attempt, $by) {
            $attempt = $this->lockedRefundDue($attempt);

            try {
                $refund = $this->gateway->refund($attempt, (string) $attempt->gateway_reference);
            } catch (Throwable) {
                $refund = null;
            }

            if (! $refund?->approved) {
                throw ValidationException::withMessages(['refund' => 'The gateway did not accept the refund. Refund it by hand and record the reference.']);
            }

            return $this->finishRefund($attempt, $by, (string) $refund->reference, 'Refunded again through the gateway.');
        });
    }

    /**
     * The office returned the money outside the system. The reference of that refund is the evidence.
     *
     * @throws ValidationException when the payment is not waiting for a refund
     */
    public function recordRefund(PaymentAttempt $attempt, User $by, string $reference, ?string $notes): PaymentAttempt
    {
        return DB::transaction(fn () => $this->finishRefund($this->lockedRefundDue($attempt), $by, $reference, $notes));
    }

    /** Locked, so two admins cannot both settle the same refund. */
    private function lockedRefundDue(PaymentAttempt $attempt): PaymentAttempt
    {
        $attempt = PaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);

        if ($attempt->status !== PaymentAttempt::REFUND_DUE) {
            throw ValidationException::withMessages(['refund' => 'This payment is not waiting for a refund.']);
        }

        return $attempt;
    }

    private function finishRefund(PaymentAttempt $attempt, User $by, string $reference, ?string $notes): PaymentAttempt
    {
        // The failure reason stays: it is the record of why the money had to be returned.
        $attempt->update([
            'status' => PaymentAttempt::REFUNDED,
            'refund_reference' => $reference,
            'refund_notes' => $notes,
            'refunded_by' => $by->id,
            'refunded_at' => now(),
        ]);

        $this->notifier->send([$attempt->user], 'payment_refunded', 'Your payment was refunded',
            "BDT {$attempt->amount} for {$attempt->invoice->student->name} was returned to {$attempt->account}. Refund reference {$reference}.");

        return $attempt;
    }

    private function fail(PaymentAttempt $attempt, string $reason): PaymentAttempt
    {
        $attempt->update(['status' => PaymentAttempt::FAILED, 'failure_reason' => $reason, 'completed_at' => now(), 'wallet_number' => null]);

        return $attempt;
    }

    /** Keep a pending attempt open but remember why the last try was refused. */
    private function remember(PaymentAttempt $attempt, string $reason): PaymentAttempt
    {
        $attempt->update(['failure_reason' => $reason]);

        return $attempt;
    }

    private function expiry(): CarbonImmutable
    {
        return CarbonImmutable::now()->addMinutes((int) config('transport.billing.gateway.attempt_minutes'));
    }

    /** "01712345678" becomes "017••••5678". */
    public static function maskNumber(string $number): string
    {
        return substr($number, 0, 3).'••••'.substr($number, -4);
    }

    /** Bangladeshi mobile number to its 11-digit local form, or null if it is not one. */
    public static function normaliseNumber(string $input): ?string
    {
        $digits = preg_replace('/\D+/', '', $input);
        $digits = preg_replace('/^(880|0)/', '0', $digits);

        return preg_match('/^01[3-9]\d{8}$/', $digits) ? $digits : null;
    }

    public static function brand(string $number): string
    {
        return match (true) {
            str_starts_with($number, '4') => 'Visa',
            (bool) preg_match('/^(5[1-5]|2(22[1-9]|2[3-9]\d|[3-6]\d\d|7[01]\d|720))/', $number) => 'Mastercard',
            default => 'Card',
        };
    }

    public static function passesLuhn(string $number): bool
    {
        $sum = 0;

        foreach (array_reverse(str_split($number)) as $i => $digit) {
            $d = (int) $digit * ($i % 2 ? 2 : 1);
            $sum += $d > 9 ? $d - 9 : $d;
        }

        return $sum % 10 === 0;
    }
}
