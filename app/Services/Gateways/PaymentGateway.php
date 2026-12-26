<?php

namespace App\Services\Gateways;

use App\Models\PaymentAttempt;

/**
 * A payment provider. The app only talks to this interface, so the sandbox
 * can be swapped for the real bKash / Nagad / card gateway without touching
 * the guardian pages or the billing rules.
 */
interface PaymentGateway
{
    /**
     * Ask the wallet (bKash or Nagad) to send a one-time code to the number.
     * Returns the code only when the gateway is a sandbox that shows it on screen.
     */
    public function sendWalletCode(PaymentAttempt $attempt, string $number): ?string;

    /** The guardian approved the payment in their wallet with the code and PIN. */
    public function confirmWallet(PaymentAttempt $attempt, string $code, string $pin): GatewayResult;

    /**
     * Charge a Visa or Mastercard, debit or credit. The card details are passed
     * straight through and must never be stored or logged.
     *
     * @param  array{number: string, expiry: string, cvv: string, name: ?string}  $card
     */
    public function chargeCard(PaymentAttempt $attempt, array $card): GatewayResult;

    /**
     * Give the money back for an approved payment that the invoice could not
     * take (for example the office recorded cash for the same fee a moment before).
     */
    public function refund(PaymentAttempt $attempt, string $reference): GatewayResult;
}
