<?php

namespace App\Console\Commands;

use App\Models\Provider;
use App\Services\BillingService;
use Illuminate\Console\Command;

class EnforceOverdueSuspensions extends Command
{
    protected $signature = 'billing:enforce-suspensions {--provider= : Only this provider ID}';

    protected $description = 'Mark overdue invoices and suspend or restore transport service';

    public function handle(BillingService $billing): int
    {
        $providers = Provider::query()
            ->where('is_active', true)
            ->when($this->option('provider'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        foreach ($providers as $provider) {
            $result = $billing->enforceOverdueSuspensions($provider->id);

            $this->info(sprintf('%s: %d invoice(s) marked overdue, %d suspended, %d restored.',
                $provider->name, $result['marked_overdue'], count($result['suspended']), count($result['restored'])));
        }

        return self::SUCCESS;
    }
}
