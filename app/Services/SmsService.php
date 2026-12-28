<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends text messages through TextBee (an Android phone used as the SMS gateway).
 *
 * With SMS_DRIVER=log (the default) nothing is sent: the message is written to the log, so
 * development and tests never text a real phone. A failed send is logged and never stops
 * the action that caused it: the in-app notification is still there.
 */
class SmsService
{
    public function enabled(): bool
    {
        return config('transport.sms.driver') === 'textbee';
    }

    /** Whether notifications of this type are also sent by SMS. */
    public function sendsType(string $type): bool
    {
        return in_array($type, config('transport.sms.types'), true);
    }

    /** "01711111111", "8801711111111" and "+8801711111111" all become "+8801711111111"; null if it is no mobile number. */
    public function normalize(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        $country = (string) config('transport.sms.country_code');

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '0')) {
            $digits = $country.substr($digits, 1);
        } elseif (! str_starts_with($digits, $country)) {
            return null;
        }

        // Bangladesh mobile numbers: country code, then 1[3-9] and eight more digits.
        if ($country === '880' && ! preg_match('/^8801[3-9]\d{8}$/', $digits)) {
            return null;
        }

        return '+'.$digits;
    }

    /** @return bool whether the gateway accepted the message (always true for the log driver) */
    public function send(?string $phone, string $message): bool
    {
        $number = $this->normalize($phone);

        if ($number === null) {
            return false;
        }

        // Demo mode: every text goes to one phone, marked with the number it was meant for.
        $redirect = $this->normalize(config('transport.sms.redirect_to'));
        if ($redirect !== null) {
            $message = "[for {$number}] {$message}";
            $number = $redirect;
        }

        $message = Str::limit($message, (int) config('transport.sms.max_length'), '...');

        if (! $this->enabled()) {
            Log::info("SMS (not sent, SMS_DRIVER=log) to {$number}: {$message}");

            return true;
        }

        $settings = config('transport.sms.textbee');

        if (blank($settings['api_key'])) {
            Log::warning('SMS not sent: TEXTBEE_API_KEY is not set.');

            return false;
        }

        try {
            $response = Http::withHeaders(['x-api-key' => $settings['api_key']])
                ->withOptions(array_filter(['verify' => $settings['ca_bundle'] ?: null]))
                ->timeout((int) $settings['timeout'])
                ->post(rtrim($settings['base_url'], '/').'/gateway/send-sms', array_filter([
                    'recipients' => [$number],
                    'message' => $message,
                    'deviceId' => $settings['device_id'],
                ]));

            if ($response->failed()) {
                Log::warning("SMS to {$number} failed: HTTP {$response->status()}");

                return false;
            }

            return true;
        } catch (Throwable $e) {
            Log::warning("SMS to {$number} failed: {$e->getMessage()}");

            return false;
        }
    }
}
