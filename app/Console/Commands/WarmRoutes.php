<?php

namespace App\Console\Commands;

use App\Models\Route;
use App\Services\RoadRouteService;
use Illuminate\Console\Command;

class WarmRoutes extends Command
{
    protected $signature = 'transport:warm-routes';

    protected $description = 'Prepare the main-road path between the stops of every active route, for the maps';

    public function handle(RoadRouteService $roads): int
    {
        // Downloading the road data can take a few minutes.
        set_time_limit(0);
        ini_set('memory_limit', '512M');

        $status = self::SUCCESS;

        foreach (Route::query()->where('is_active', true)->with('routeStops.stop')->get() as $route) {
            $points = $route->routeStops->sortBy('stop_order')
                ->map(fn ($rs) => [$rs->stop->latitude, $rs->stop->longitude])
                ->filter(fn ($p) => $p[0] !== null && $p[1] !== null)
                ->values()->all();

            $this->info("{$route->name}: ".count($points).' stops');
            $result = $roads->warm($points);
            $this->line("  {$result['done']} legs on main roads, {$result['failed']} not found (they use the plain road route)");

            if ($result['failed'] > 0) {
                $status = self::FAILURE;
            }
        }

        return $status;
    }
}
