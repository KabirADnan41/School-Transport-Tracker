<?php

namespace App\Console\Commands;

use App\Models\Provider;
use App\Services\BillingService;
use Illuminate\Console\Command;

class SendPaymentReminders extends Command
{
    protected $signature = 'billing:send-reminders {--provider= : Only this provider ID}';

    protected $description = 'Remind guardians about unpaid transport fee invoices before and after the due date';

    public function handle(BillingService $billing): int
    {
        $providers = Provider::query()
            ->where('is_active', true)
            ->when($this->option('provider'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        foreach ($providers as $provider) {
            $this->info("{$provider->name}: {$billing->sendDueReminders($provider->id)} reminder(s) sent.");
        }

        return self::SUCCESS;
    }
}
