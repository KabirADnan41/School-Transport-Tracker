<?php

namespace App\Http\Controllers;

use App\Models\LocationPing;
use App\Models\Trip;
use App\Models\User;
use App\Services\TripProgressService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * F8 live location tracking: the driver's phone posts its position every few
 * seconds and guardian / dispatcher maps poll the live feed.
 */
class LocationController extends Controller
{
    public function __construct(private TripProgressService $progress) {}

    /** Driver mode: shares the phone's location and has a big "Arrived" button. */
    public function drive(Request $request, Trip $trip): View
    {
        abort_unless($request->user()->id === $trip->driver_id, 403);

        $trip->load(['route', 'vehicle', 'tripStops.stop']);
        $trip->tripStops->each->setRelation('trip', $trip);

        return view('driver.live', [
            'trip' => $trip,
            'next' => $this->progress->nextStop($trip),
            'delay' => $this->progress->currentDelay($trip),
            'roadLegs' => $this->progress->roadLegs($trip),
            'expected' => $this->progress->expectedTimes($trip),
            'pingSeconds' => config('transport.tracking.ping_seconds'),
        ]);
    }

    /** Receives one location fix from the driver's phone. */
    public function store(Request $request, Trip $trip): JsonResponse
    {
        abort_unless($request->user()->id === $trip->driver_id, 403);

        if ($trip->status !== Trip::STATUS_IN_PROGRESS) {
            return response()->json(['message' => 'Location is only shared while the trip is running.'], 422);
        }

        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'speed_kmh' => ['nullable', 'numeric', 'between:0,200'],
        ]);

        $now = CarbonImmutable::now();
        $previous = $trip->locationPings()->latest('recorded_at')->latest('id')->first();

        $ping = $trip->locationPings()->create([
            'driver_id' => $request->user()->id,
            'latitude' => $data['latitude'],
            'longitude' => $data['longitude'],
            // Phones often report no speed (e.g. on Wi-Fi positioning); derive it from the last fix.
            'speed_kmh' => $data['speed_kmh'] ?? $this->derivedSpeed($previous, (float) $data['latitude'], (float) $data['longitude'], $now),
            'recorded_at' => $now,
        ]);

        return response()->json([
            'recorded_at' => $ping->recorded_at->format('g:i:s A'),
            'speed_kmh' => $ping->speed_kmh !== null ? round($ping->speed_kmh) : null,
            'next_in_seconds' => config('transport.tracking.ping_seconds'),
        ], 201);
    }

    /** JSON feed polled by guardian and dispatcher maps. */
    public function live(Request $request, Trip $trip): JsonResponse
    {
        abort_unless($trip->isVisibleTo($request->user()), 404);

        return response()->json($this->progress->snapshot($trip, $request->user()));
    }

    /** Guardian view: today's bus for each of their children's routes. */
    public function track(Request $request): View
    {
        $user = $request->user();
        abort_unless($user->hasRole(User::ROLE_GUARDIAN), 403);

        // One trip per route: the running one, else the next one due, else the last one finished.
        $trips = Trip::query()
            ->visibleTo($user)
            ->whereDate('trip_date', today()->toDateString())
            ->where('status', '!=', Trip::STATUS_CANCELLED)
            ->with('route')
            ->orderByRaw("case when shift = 'morning' then 0 else 1 end")
            ->get()
            ->groupBy('route_id')
            ->map(fn ($routeTrips) => $routeTrips->firstWhere('status', Trip::STATUS_IN_PROGRESS)
                ?? $routeTrips->firstWhere('status', Trip::STATUS_SCHEDULED)
                ?? $routeTrips->last())
            ->sortBy(fn (Trip $t) => $t->route->name)
            ->values();

        return view('guardian.track', ['trips' => $trips]);
    }

    private function derivedSpeed(?LocationPing $previous, float $lat, float $lng, CarbonImmutable $now): ?float
    {
        if (! $previous) {
            return null;
        }

        $seconds = $previous->recorded_at->diffInSeconds($now, true);

        // Too close together to be meaningful, or a gap long enough that the bus may have stopped.
        if ($seconds < 3 || $seconds > 300) {
            return null;
        }

        $km = $this->distanceKm($previous->latitude, $previous->longitude, $lat, $lng);

        $speed = round($km / ($seconds / 3600), 2);

        // No bus drives 120 km/h between two fixes: that is a jump (a stop arrival, a bad GPS fix), not speed.
        return $speed > 120 ? null : $speed;
    }

    private function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $rad = M_PI / 180;
        $a = sin(($lat2 - $lat1) * $rad / 2) ** 2
            + cos($lat1 * $rad) * cos($lat2 * $rad) * sin(($lng2 - $lng1) * $rad / 2) ** 2;

        return 6371 * 2 * asin(min(1, sqrt($a)));
    }
}
