<?php

namespace App\Services\Gateways;

use Illuminate\Http\Request;
use RuntimeException;

/** No gateway can take money here (misconfigured, or the sandbox in production). Logged, and shown politely. */
class PaymentGatewayUnavailable extends RuntimeException
{
    public const MESSAGE = 'Online payment is not available right now. Please pay at the school office.';

    public function render(Request $request)
    {
        return $request->expectsJson()
            ? response()->json(['message' => self::MESSAGE], 503)
            : back()->withErrors(['payment' => self::MESSAGE]);
    }
}
