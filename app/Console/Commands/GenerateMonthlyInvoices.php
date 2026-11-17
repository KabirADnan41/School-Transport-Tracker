<?php

namespace App\Console\Commands;

use App\Models\Provider;
use App\Services\BillingService;
use Illuminate\Console\Command;

class GenerateMonthlyInvoices extends Command
{
    protected $signature = 'billing:generate-invoices
                            {--month= : Billing month (YYYY-MM), defaults to this month}
                            {--provider= : Only this provider ID}';

    protected $description = 'Create monthly transport fee invoices for every riding student';

    public function handle(BillingService $billing): int
    {
        $month = $this->option('month') ?? now()->format('Y-m');

        $providers = Provider::query()
            ->where('is_active', true)
            ->when($this->option('provider'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        foreach ($providers as $provider) {
            $result = $billing->generateMonthlyInvoices($provider->id, $month);

            $this->info("{$provider->name}: ".count($result['created'])." invoice(s) created for {$month}.");

            foreach ($result['skipped'] as $reason) {
                $this->line("  - skipped {$reason}");
            }
        }

        return self::SUCCESS;
    }
}
