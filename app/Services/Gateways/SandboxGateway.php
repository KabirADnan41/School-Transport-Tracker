<?php

namespace App\Services\Gateways;

use App\Models\PaymentAttempt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * A pretend gateway for development and the viva: no real money moves.
 *
 *   Wallets: the code is shown on screen; PIN 12345 approves; a number ending
 *            0000 has insufficient balance.
 *   Cards:   4242 4242 4242 4242 approves, 4000 0000 0000 0002 is declined,
 *            4000 0000 0000 9995 has insufficient funds; any other valid
 *            Visa or Mastercard approves.
 */
class SandboxGateway implements PaymentGateway
{
    public const PIN = '12345';

    public function sendWalletCode(PaymentAttempt $attempt, string $number): ?string
    {
        $code = (string) random_int(100000, 999999);
        $attempt->update(['otp_hash' => Hash::make($code)]);

        return $code;
    }

    public function confirmWallet(PaymentAttempt $attempt, string $code, string $pin): GatewayResult
    {
        if (! $attempt->otp_hash || ! Hash::check($code, $attempt->otp_hash)) {
            return GatewayResult::declined('That code is not correct.');
        }

        if ($pin !== self::PIN) {
            return GatewayResult::declined('Wrong PIN.');
        }

        if (str_ends_with($attempt->account, '0000')) {
            return GatewayResult::declined('Insufficient balance in the wallet.');
        }

        return GatewayResult::approved($this->reference($attempt->method));
    }

    public function chargeCard(PaymentAttempt $attempt, array $card): GatewayResult
    {
        return match ($card['number']) {
            '4000000000000002' => GatewayResult::declined('The card was declined by the bank.'),
            '4000000000009995' => GatewayResult::declined('Insufficient funds on the card.'),
            default => GatewayResult::approved($this->reference('card')),
        };
    }

    public function refund(PaymentAttempt $attempt, string $reference): GatewayResult
    {
        return GatewayResult::approved($this->reference('refund'));
    }

    private function reference(string $method): string
    {
        return 'SBX-'.strtoupper($method).'-'.Str::upper(Str::random(10));
    }
}
