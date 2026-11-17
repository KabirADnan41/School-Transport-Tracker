<?php

namespace App\Console\Commands;

use App\Services\TripService;
use Illuminate\Console\Command;

class CheckTripDelays extends Command
{
    protected $signature = 'trips:check-delays';

    protected $description = 'Raise alerts for buses that are late to their next stop or have not started';

    public function handle(TripService $trips): int
    {
        $count = $trips->detectOverdueStops();

        $this->info("{$count} delay alert(s) raised or escalated.");

        return self::SUCCESS;
    }
}
