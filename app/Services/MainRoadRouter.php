<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use SplPriorityQueue;
use Throwable;

/**
 * Finds a drivable path that prefers main roads and only uses residential
 * streets, living streets and service alleys where there is no better way
 * (typically the last stretch to a stop inside a block).
 *
 * The public routing servers only minimise travel time and cannot be told
 * to avoid alleys, so this routes over OpenStreetMap road data itself: every
 * road segment costs its length times a penalty for its class.
 */
class MainRoadRouter
{
    /** Cost multiplier per OpenStreetMap highway class (1 = the preferred roads). */
    private const PENALTY = [
        'motorway' => 1.0, 'motorway_link' => 1.1,
        'trunk' => 1.0, 'trunk_link' => 1.1,
        'primary' => 1.0, 'primary_link' => 1.1,
        'secondary' => 1.15, 'secondary_link' => 1.25,
        'tertiary' => 1.4, 'tertiary_link' => 1.5,
        'unclassified' => 2.5,
        'residential' => 4.0,
        'living_street' => 8.0,
        'service' => 10.0,
    ];

    /** Driving off the road to reach a stop costs more than any street, so it only bridges the last few metres. */
    private const OFF_ROAD_PENALTY = 12.0;

    /**
     * How many of the nearest road nodes a stop may join the roads at. Several
     * are needed: the nearest few can all sit on a one-way or an isolated bit
     * of street that leads nowhere.
     */
    private const SNAP_TRIES = 60;

    /**
     * Road data for getting from one point to another, downloaded once and
     * kept: the main roads over the whole stretch (so a long leg stays small)
     * plus every street type close to both ends, where the bus has to leave or
     * join the main roads.
     *
     * @return list<array{0: string, 1: int, 2: list<int>, 3: list<array{0: float, 1: float}>}>|null
     */
    public function ways(array $from, array $to): ?array
    {
        $pad = (float) config('transport.routing.main_roads.padding');
        $near = (float) config('transport.routing.main_roads.near_stop');
        $box = fn (float $lat1, float $lng1, float $lat2, float $lng2, float $p) => sprintf(
            '(%.5f,%.5f,%.5f,%.5f)', min($lat1, $lat2) - $p, min($lng1, $lng2) - $p, max($lat1, $lat2) + $p, max($lng1, $lng2) + $p
        );

        $whole = $box($from[0], $from[1], $to[0], $to[1], $pad);
        $endA = $box($from[0], $from[1], $from[0], $from[1], $near);
        $endB = $box($to[0], $to[1], $to[0], $to[1], $near);

        // The same data serves both directions, so the key does not depend on the order.
        $ends = [$endA, $endB];
        sort($ends);
        $key = 'osm-ways:'.md5($whole.implode('', $ends));

        if (($cached = Cache::get($key)) !== null) {
            return $cached;
        }

        $main = 'motorway|trunk|primary|secondary|tertiary|unclassified|motorway_link|trunk_link|primary_link|secondary_link|tertiary_link';
        $all = implode('|', array_keys(self::PENALTY));
        $query = "[out:json][timeout:120];(way[\"highway\"~\"^({$main})\$\"]{$whole};way[\"highway\"~\"^({$all})\$\"]{$endA};way[\"highway\"~\"^({$all})\$\"]{$endB};);out geom;";

        foreach ((array) config('transport.routing.main_roads.overpass') as $endpoint) {
            try {
                $response = Http::timeout((int) config('transport.routing.main_roads.timeout'))
                    ->withOptions(array_filter(['verify' => config('transport.routing.ca_bundle')]))
                    ->withHeaders(['User-Agent' => 'school-transport-tracker'])
                    ->asForm()
                    ->post($endpoint, ['data' => $query]);

                $elements = $response->json('elements');
            } catch (Throwable) {
                continue;
            }

            if (! $response->ok() || ! is_array($elements) || $elements === []) {
                continue;
            }

            $ways = [];
            foreach ($elements as $way) {
                $tags = $way['tags'] ?? [];
                $oneway = ($tags['oneway'] ?? '') === '-1' ? -1
                    : (in_array($tags['oneway'] ?? '', ['yes', 'true', '1'], true) || ($tags['junction'] ?? '') === 'roundabout' ? 1 : 0);
                $ways[] = [
                    $tags['highway'] ?? 'residential',
                    $oneway,
                    $way['nodes'] ?? [],
                    array_map(fn ($g) => [(float) $g['lat'], (float) $g['lon']], $way['geometry'] ?? []),
                ];
            }

            Cache::forever($key, $ways);

            return $ways;
        }

        return null;
    }

    /**
     * Cheapest path from one point to another over the given roads, as
     * [lat, lng] points starting and ending exactly at the two points.
     * Null when the two cannot be joined by road.
     *
     * @param  list<array{0: string, 1: int, 2: list<int>, 3: list<array{0: float, 1: float}>}>  $ways
     * @return list<array{0: float, 1: float}>|null
     */
    public function route(array $ways, array $from, array $to): ?array
    {
        $coords = [];
        $adjacent = [];

        foreach ($ways as [$class, $oneway, $nodes, $geometry]) {
            $penalty = self::PENALTY[$class] ?? self::PENALTY['residential'];

            for ($i = 0; $i < count($nodes) - 1; $i++) {
                if (! isset($geometry[$i], $geometry[$i + 1])) {
                    continue;
                }
                [$a, $b] = [$nodes[$i], $nodes[$i + 1]];
                $coords[$a] = $geometry[$i];
                $coords[$b] = $geometry[$i + 1];
                $cost = $this->metres($geometry[$i], $geometry[$i + 1]) * $penalty;

                if ($oneway >= 0) {
                    $adjacent[$a][] = [$b, $cost];
                }
                if ($oneway <= 0) {
                    $adjacent[$b][] = [$a, $cost];
                }
            }
        }

        $nodes = $this->cheapest(
            $adjacent,
            $this->nearest($coords, $from),
            $this->nearest($coords, $to),
        );

        if ($nodes !== null) {
            return array_merge([$from], array_map(fn ($n) => $coords[$n], $nodes), [$to]);
        }

        return null;
    }

    /** @return array<int, float> the closest road nodes to the point, each with the cost of walking the bus onto it */
    private function nearest(array $coords, array $point): array
    {
        $best = [];

        foreach ($coords as $id => $c) {
            $best[$id] = ($c[0] - $point[0]) ** 2 + (($c[1] - $point[1]) * 0.99) ** 2;
        }

        asort($best);

        $nodes = [];
        foreach (array_slice(array_keys($best), 0, self::SNAP_TRIES) as $id) {
            $nodes[$id] = $this->metres($coords[$id], $point) * self::OFF_ROAD_PENALTY;
        }

        return $nodes;
    }

    /**
     * One search from all the start nodes at once to the first end node it
     * reaches cheaply enough.
     *
     * @param  array<int, float>  $starts  node => cost of joining the roads there
     * @param  array<int, float>  $ends  node => cost of leaving the roads there
     * @return list<int>|null node ids from start to end
     */
    private function cheapest(array $adjacent, array $starts, array $ends): ?array
    {
        $dist = $starts;
        $previous = [];
        $queue = new SplPriorityQueue;
        foreach ($starts as $node => $cost) {
            $queue->insert($node, -$cost);
        }

        $bestEnd = null;
        $bestCost = INF;

        while (! $queue->isEmpty()) {
            $node = $queue->extract();

            if ($dist[$node] >= $bestCost) {
                break;
            }

            if (isset($ends[$node]) && $dist[$node] + $ends[$node] < $bestCost) {
                $bestCost = $dist[$node] + $ends[$node];
                $bestEnd = $node;
            }

            foreach ($adjacent[$node] ?? [] as [$next, $cost]) {
                $d = $dist[$node] + $cost;

                if ($d < ($dist[$next] ?? INF)) {
                    $dist[$next] = $d;
                    $previous[$next] = $node;
                    $queue->insert($next, -$d);
                }
            }
        }

        if ($bestEnd === null) {
            return null;
        }

        $path = [$bestEnd];
        while (isset($previous[$path[0]])) {
            array_unshift($path, $previous[$path[0]]);
        }

        return $path;
    }

    private function metres(array $a, array $b): float
    {
        $r = M_PI / 180;
        $h = sin(($b[0] - $a[0]) * $r / 2) ** 2
            + cos($a[0] * $r) * cos($b[0] * $r) * sin(($b[1] - $a[1]) * $r / 2) ** 2;

        return 6371000 * 2 * asin(min(1, sqrt($h)));
    }
}
