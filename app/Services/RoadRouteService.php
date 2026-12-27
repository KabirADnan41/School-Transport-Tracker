<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Turns a list of stop coordinates into the path a bus can actually drive.
 *
 * Each leg between two consecutive stops is fetched from an OSRM routing
 * server (road geometry, so the line follows streets instead of cutting
 * through buildings). Results are cached because a route's stops rarely
 * change. If the routing server is unreachable the leg falls back to a
 * straight line, so the map still works.
 */
class RoadRouteService
{
    public function __construct(private MainRoadRouter $mainRoads) {}

    /**
     * Work out the main-road path of every leg ahead of time (slow: it downloads
     * the road data once). Maps then show these paths instantly. Run from the
     * console, never from a page request.
     *
     * @param  list<array{0: float, 1: float}>  $points
     * @return array{done: int, failed: int}
     */
    public function warm(array $points): array
    {
        $result = ['done' => 0, 'failed' => 0];
        // Both directions: one-way streets can make the way back differ, and
        // the afternoon trip runs the stops in reverse.
        foreach ([$points, array_reverse($points)] as $ordered) {
            for ($i = 0; $i < count($ordered) - 1; $i++) {
                $ways = $this->mainRoads->ways($ordered[$i], $ordered[$i + 1]);
                $path = $ways ? $this->mainRoads->route($ways, $ordered[$i], $ordered[$i + 1]) : null;

                if ($path) {
                    Cache::forever($this->mainKey($ordered[$i], $ordered[$i + 1]), $path);
                    $result['done']++;
                } else {
                    $result['failed']++;
                }
            }
        }

        return $result;
    }

    private function mainKey(array $from, array $to): string
    {
        return sprintf('road-main:%.5f,%.5f:%.5f,%.5f', $from[0], $from[1], $to[0], $to[1]);
    }

    /**
     * @param  list<array{0: float, 1: float}>  $points  [lat, lng] in trip order
     * @return list<list<array{0: float, 1: float}>> one path per leg (points.count - 1 legs)
     */
    public function legs(array $points): array
    {
        $legs = [];

        for ($i = 0; $i < count($points) - 1; $i++) {
            $legs[] = $this->leg($points[$i], $points[$i + 1]);
        }

        return $legs;
    }

    /** @return list<array{0: float, 1: float}> */
    private function leg(array $from, array $to): array
    {
        $straight = [$from, $to];

        if (! config('transport.routing.enabled')) {
            return $straight;
        }

        // Preferred: the main-road path prepared by `transport:warm-routes`.
        if (($main = Cache::get($this->mainKey($from, $to))) !== null) {
            return $main;
        }

        $key = sprintf('road-leg:%.5f,%.5f:%.5f,%.5f', $from[0], $from[1], $to[0], $to[1]);

        if (($cached = Cache::get($key)) !== null) {
            return $cached;
        }

        try {
            $url = rtrim(config('transport.routing.url'), '/')
                ."/{$from[1]},{$from[0]};{$to[1]},{$to[0]}";

            $response = Http::timeout((int) config('transport.routing.timeout'))
                ->withOptions(array_filter(['verify' => config('transport.routing.ca_bundle')]))
                ->get($url, ['overview' => 'full', 'geometries' => 'geojson']);

            $coordinates = $response->json('routes.0.geometry.coordinates');

            if ($response->ok() && is_array($coordinates) && count($coordinates) >= 2) {
                // GeoJSON is [lng, lat]; the map wants [lat, lng].
                $path = array_map(fn ($c) => [(float) $c[1], (float) $c[0]], $coordinates);
                Cache::forever($key, $path);

                return $path;
            }
        } catch (Throwable) {
            // fall through to the straight line
        }

        // Do not keep retrying a down server on every 10 s poll.
        Cache::put($key, $straight, now()->addMinutes(5));

        return $straight;
    }
}
