<?php

namespace App\Console\Commands;

use App\Models\LocationPing;
use Illuminate\Console\Command;

class PruneLocationPings extends Command
{
    protected $signature = 'tracking:prune-pings';

    protected $description = 'Delete GPS pings older than the retention period';

    public function handle(): int
    {
        $days = (int) config('transport.tracking.retention_days');

        $deleted = LocationPing::query()
            ->where('recorded_at', '<', now()->subDays($days))
            ->delete();

        $this->info("{$deleted} GPS ping(s) older than {$days} days deleted.");

        return self::SUCCESS;
    }
}
