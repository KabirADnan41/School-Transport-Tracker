<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\Student;
use App\Models\User;
use App\Services\BillingService;
use App\Services\SmsService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** Text messages to guardians through TextBee, next to the in-app notifications. */
class SmsReminderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-01 06:00:00'));
        CarbonImmutable::setTestNow(Carbon::now());
        $this->seed();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    private function useTextBee(int $status = 201): void
    {
        config([
            'transport.sms.driver' => 'textbee',
            'transport.sms.textbee.api_key' => 'test-key',
            'transport.sms.textbee.device_id' => 'device-1',
        ]);
        Http::fake(['api.textbee.dev/*' => Http::response(['data' => ['success' => $status < 300]], $status)]);
    }

    public function test_phone_numbers_are_normalised_and_junk_is_rejected(): void
    {
        $sms = app(SmsService::class);

        foreach (['01711111111', '8801711111111', '+8801711111111', '017-1111-1111'] as $input) {
            $this->assertSame('+8801711111111', $sms->normalize($input), $input);
        }
        foreach (['', null, '12345', '0111111111', '+14155550123', 'abc'] as $input) {
            $this->assertNull($sms->normalize($input), (string) $input);
        }
    }

    public function test_with_the_log_driver_nothing_is_sent(): void
    {
        Http::fake();
        Log::spy();

        $this->assertTrue(app(SmsService::class)->send('01711111111', 'Hello'));

        Http::assertNothingSent();
        Log::shouldHaveReceived('info')->once();
    }

    public function test_textbee_receives_the_message_with_the_api_key_and_device(): void
    {
        $this->useTextBee();

        $this->assertTrue(app(SmsService::class)->send('01711111111', 'Hello'));

        Http::assertSent(fn ($request) => $request->url() === 'https://api.textbee.dev/api/v1/gateway/send-sms'
            && $request->header('x-api-key') === ['test-key']
            && $request['recipients'] === ['+8801711111111']
            && $request['message'] === 'Hello'
            && $request['deviceId'] === 'device-1');
    }

    public function test_a_gateway_failure_is_swallowed(): void
    {
        $this->useTextBee(500);
        $this->assertFalse(app(SmsService::class)->send('01711111111', 'Hello'));

        Http::fake(['api.textbee.dev/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout')]);
        $this->assertFalse(app(SmsService::class)->send('01711111111', 'Hello'));
    }

    public function test_demo_redirect_sends_every_text_to_one_number_and_names_the_real_recipient(): void
    {
        $this->useTextBee();
        config(['transport.sms.redirect_to' => '01711000000']);

        $this->assertTrue(app(SmsService::class)->send('01700000009', 'Hello'));

        Http::assertSent(fn ($request) => $request['recipients'] === ['+8801711000000']
            && $request['message'] === '[for +8801700000009] Hello');
    }

    public function test_no_api_key_means_nothing_is_sent(): void
    {
        $this->useTextBee();
        config(['transport.sms.textbee.api_key' => null]);

        $this->assertFalse(app(SmsService::class)->send('01711111111', 'Hello'));
        Http::assertNothingSent();
    }

    public function test_a_suspension_notice_is_texted_to_the_guardian_and_still_saved_in_app(): void
    {
        $this->useTextBee();
        $guardian = User::where('email', 'guardian2@example.com')->firstOrFail();

        $result = app(BillingService::class)->enforceOverdueSuspensions($guardian->provider_id);

        $this->assertContains('Nabil Islam', $result['suspended']);
        $this->assertGreaterThan(0, Notification::where('user_id', $guardian->id)->where('type', 'service_suspended')->count());
        Http::assertSent(fn ($request) => $request['recipients'] === [app(SmsService::class)->normalize($guardian->phone)]
            && str_contains($request['message'], 'Nabil Islam'));
    }

    public function test_only_guardians_are_texted_and_only_for_the_chosen_types(): void
    {
        $this->useTextBee();
        $guardian = User::where('email', 'guardian2@example.com')->firstOrFail();
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $notifier = app(\App\Services\NotificationService::class);

        $notifier->send([$admin], 'payment_reminder', 'Reminder', 'Staff are not texted.');
        $notifier->send([$guardian], 'route_change', 'Route changed', 'Not an SMS type.');
        Http::assertNothingSent();

        // The same guardian twice, and two accounts on one phone, are texted once.
        $notifier->send([$guardian, $guardian], 'bus_delay', 'Your bus is running late', 'About 12 min late.');
        Http::assertSentCount(1);
    }

    public function test_a_failing_gateway_does_not_stop_the_notification(): void
    {
        $this->useTextBee(500);
        $guardian = User::where('email', 'guardian2@example.com')->firstOrFail();

        $count = app(\App\Services\NotificationService::class)->send([$guardian], 'bus_delay', 'Late', 'Late.');

        $this->assertSame(1, $count);
        $this->assertSame(1, Notification::where('user_id', $guardian->id)->where('type', 'bus_delay')->count());
    }
}
