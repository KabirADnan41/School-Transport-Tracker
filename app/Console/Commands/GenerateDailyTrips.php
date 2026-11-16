<?php

namespace App\Console\Commands;

use App\Models\Provider;
use App\Services\TripService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class GenerateDailyTrips extends Command
{
    protected $signature = 'trips:generate
                            {--date= : Date to schedule (YYYY-MM-DD), defaults to today}
                            {--provider= : Only this provider ID}';

    protected $description = 'Create the day\'s trips and stop timetables from active staff assignments';

    public function handle(TripService $trips): int
    {
        $date = CarbonImmutable::parse($this->option('date') ?? today());

        $providers = Provider::query()
            ->where('is_active', true)
            ->when($this->option('provider'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        foreach ($providers as $provider) {
            $result = $trips->generateDailyTrips($provider->id, $date);

            $this->info("{$provider->name}: ".count($result['created'])." trip(s) created for {$date->toDateString()}.");

            foreach ($result['skipped'] as $reason) {
                $this->line("  - skipped {$reason}");
            }
        }

        return self::SUCCESS;
    }
}
