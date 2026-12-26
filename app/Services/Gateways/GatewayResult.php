<?php

namespace App\Services\Gateways;

final class GatewayResult
{
    private function __construct(public readonly bool $approved, public readonly string $message, public readonly ?string $reference = null) {}

    public static function approved(string $reference): self
    {
        return new self(true, 'Approved', $reference);
    }

    public static function declined(string $message): self
    {
        return new self(false, $message);
    }
}
