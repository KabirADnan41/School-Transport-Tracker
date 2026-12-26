<?php

namespace Tests\Feature;

use App\Services\MainRoadRouter;
use App\Services\RoadRouteService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The map route follows roads from a routing server and degrades to a straight line. */
class RoadRouteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['transport.routing.enabled' => true]);
        Cache::flush();
    }

    public function test_a_leg_follows_the_road_geometry_and_is_cached(): void
    {
        Http::fake(['*' => Http::response(['routes' => [['geometry' => ['coordinates' => [[90.1, 23.1], [90.2, 23.1], [90.2, 23.2]]]]]])]);
        $service = app(RoadRouteService::class);

        $legs = $service->legs([[23.1, 90.1], [23.2, 90.2]]);

        $this->assertSame([[23.1, 90.1], [23.1, 90.2], [23.2, 90.2]], $legs[0]); // [lat, lng], via the corner
        $service->legs([[23.1, 90.1], [23.2, 90.2]]);
        Http::assertSentCount(1);
    }

    public function test_it_falls_back_to_a_straight_line_when_routing_is_unavailable(): void
    {
        Http::fake(['*' => Http::response('down', 503)]);

        $legs = app(RoadRouteService::class)->legs([[23.1, 90.1], [23.2, 90.2]]);

        $this->assertSame([[[23.1, 90.1], [23.2, 90.2]]], $legs);
    }

    public function test_main_roads_are_preferred_over_a_shorter_alley_but_an_alley_is_used_when_needed(): void
    {
        // A 4-node square: A-B is a short residential alley, A-C-D-B goes round via a primary road.
        //   C ---- D        A(0,0) B(0,0.002)   alley A-B: ~222 m
        //   |      |        C(0.0015,0) D(0.0015,0.002) primary C-D, tertiary A-C and D-B (~167 m, 222 m, 167 m)
        //   A -alley- B     round trip via C-D: 556 m, but the alley costs 4x
        $ways = [
            ['residential', 0, [1, 2], [[0.0, 0.0], [0.0, 0.002]]],
            ['tertiary', 0, [1, 3], [[0.0, 0.0], [0.0015, 0.0]]],
            ['primary', 0, [3, 4], [[0.0015, 0.0], [0.0015, 0.002]]],
            ['tertiary', 0, [4, 2], [[0.0015, 0.002], [0.0, 0.002]]],
        ];
        $router = app(MainRoadRouter::class);

        $path = $router->route($ways, [0.0, 0.0], [0.0, 0.002]);
        $this->assertContains([0.0015, 0.0], $path);   // went round by the main road
        $this->assertCount(6, $path); // from, A, C, D, B, to: not the 4-point straight alley

        // With no main road to use, the alley is taken.
        $alleyOnly = [$ways[0]];
        $this->assertSame([[0.0, 0.0], [0.0, 0.0], [0.0, 0.002], [0.0, 0.002]], $router->route($alleyOnly, [0.0, 0.0], [0.0, 0.002]));
    }
}
