<?php

namespace App\Console\Commands;

use App\Models\Provider;
use App\Services\RouteChangeService;
use Illuminate\Console\Command;

class ApplyRouteChanges extends Command
{
    // No --date option on purpose: it would let a future change be applied early.
    protected $signature = 'route-changes:apply {--provider= : Only this provider ID}';

    protected $description = 'Move students whose approved route change has reached its effective date';

    public function handle(RouteChangeService $changes): int
    {
        $providers = Provider::query()
            ->where('is_active', true)
            ->when($this->option('provider'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        foreach ($providers as $provider) {
            $result = $changes->applyDue($provider->id, today());

            $this->info("{$provider->name}: {$result['applied']} change(s) applied, {$result['blocked']} blocked.");
        }

        return self::SUCCESS;
    }
}
