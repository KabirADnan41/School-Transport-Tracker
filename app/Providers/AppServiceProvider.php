<?php

namespace App\Providers;

use App\Services\Gateways\PaymentGateway;
use App\Services\Gateways\PaymentGatewayUnavailable;
use App\Services\Gateways\SandboxGateway;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Online payments go through one gateway. The sandbox is for development only.
        $this->app->bind(PaymentGateway::class, function () {
            $driver = config('transport.billing.gateway.driver');

            if ($driver === 'sandbox' && $this->app->isProduction()) {
                throw new PaymentGatewayUnavailable('The sandbox payment gateway cannot be used in production. Set PAYMENT_GATEWAY to a real gateway.');
            }

            return match ($driver) {
                'sandbox' => new SandboxGateway,
                default => throw new PaymentGatewayUnavailable("Unknown payment gateway [{$driver}]."),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Guardians see their unpaid transport fees at the top of every page.
        View::composer('partials.dues-banner', function ($view) {
            $user = auth()->user();
            $guardian = $user?->role === User::ROLE_GUARDIAN ? $user->guardian : null;

            $view->with('dues', $guardian
                ? Invoice::outstanding()->forGuardian($guardian)->with('student')->orderBy('due_date')->get()
                    ->filter(fn (Invoice $invoice) => (float) $invoice->balance() > 0)
                : collect());
        });

        // Unread badge in the header; the partial is only included for signed-in users.
        View::composer('partials.notification-badge', function ($view) {
            $view->with('unreadCount', Notification::where('user_id', auth()->id())->where('is_read', false)->count());
        });
    }
}
