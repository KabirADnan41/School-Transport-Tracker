<?php

namespace App\Services;

use App\Models\LocationPing;
use App\Models\Student;
use App\Models\Trip;
use App\Models\TripStop;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Where a bus is and when it will reach each stop (F8 live location, F9 stop
 * progress). The expected time of every stop not yet reached is its scheduled
 * time plus the trip's current delay.
 */
class TripProgressService
{
    public function __construct(private RoadRouteService $roads) {}

    /**
     * The road path of each leg between consecutive stops (one entry per
     * leg), or null when a stop has no coordinates.
     *
     * @return list<list<array{0: float, 1: float}>>|null
     */
    public function roadLegs(Trip $trip): ?array
    {
        $points = $trip->tripStops->map(fn (TripStop $s) => [$s->stop->latitude, $s->stop->longitude])->values();

        if ($points->count() < 2 || $points->contains(fn ($p) => $p[0] === null || $p[1] === null)) {
            return null;
        }

        return $this->roads->legs($points->all());
    }

    /**
     * Minutes the bus is running behind its timetable: positive = late,
     * negative = early.
     *
     * It follows the most recent arrival (so every new or corrected arrival
     * time moves the stops after it), and grows while the bus is already past
     * the scheduled time of its next stop.
     */
    public function currentDelay(Trip $trip, ?CarbonInterface $now = null): int
    {
        $delay = (int) $this->lastReached($trip)?->delay_minutes;

        if (! in_array($trip->status, [Trip::STATUS_SCHEDULED, Trip::STATUS_IN_PROGRESS], true)) {
            return $delay;
        }

        $now = CarbonImmutable::instance($now ?? now());
        $scheduled = $this->nextStop($trip)?->scheduledAt();

        if ($scheduled && $now->greaterThan($scheduled)) {
            $delay = max($delay, (int) $scheduled->diffInMinutes($now));
        }

        return $delay;
    }

    /**
     * Expected arrival at a stop: the actual time once reached, otherwise the
     * scheduled time plus the current delay. A stop the bus has not reached
     * is never expected earlier than now.
     */
    public function expectedAt(TripStop $tripStop, int $delay, ?CarbonInterface $now = null): ?CarbonImmutable
    {
        if ($tripStop->arrived_at) {
            return CarbonImmutable::instance($tripStop->arrived_at);
        }

        $expected = $tripStop->scheduledAt()?->addMinutes($delay);

        if ($expected && $now && $expected->lessThan($now)) {
            return CarbonImmutable::instance($now)->startOfMinute();
        }

        return $expected;
    }

    /**
     * Expected time of every stop on the trip, keyed by trip-stop id.
     *
     * @return \Illuminate\Support\Collection<int, CarbonImmutable|null>
     */
    public function expectedTimes(Trip $trip, ?CarbonInterface $now = null)
    {
        $now = CarbonImmutable::instance($now ?? now());
        $running = in_array($trip->status, [Trip::STATUS_SCHEDULED, Trip::STATUS_IN_PROGRESS], true);
        $delay = $this->currentDelay($trip, $now);

        return $trip->tripStops->mapWithKeys(fn (TripStop $s) => [
            $s->id => $running || $s->arrived_at ? $this->expectedAt($s, $delay, $running ? $now : null) : null,
        ]);
    }

    /** How many stops the bus still has to reach before (and including) this one; 0 once reached. */
    public function stopsAway(Trip $trip, TripStop $tripStop): int
    {
        if ($tripStop->arrived_at || $trip->status === Trip::STATUS_COMPLETED) {
            return 0;
        }

        return $tripStop->stop_order - (int) $this->lastReached($trip)?->stop_order;
    }

    /**
     * Everything a live map needs, as plain data for the JSON endpoint.
     *
     * @return array<string, mixed>
     */
    public function snapshot(Trip $trip, User $viewer, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());

        $trip->loadMissing(['route', 'vehicle', 'driver', 'tripStops.stop']);
        $trip->tripStops->each->setRelation('trip', $trip);

        $running = in_array($trip->status, [Trip::STATUS_SCHEDULED, Trip::STATUS_IN_PROGRESS], true);
        $delay = $this->currentDelay($trip, $now);
        $current = $this->lastReached($trip);
        $next = $running ? $this->nextStop($trip) : null;
        $times = $this->expectedTimes($trip, $now);

        $stops = $trip->tripStops->map(function (TripStop $s) use ($trip, $next, $times) {
            $expected = $times[$s->id];

            return [
                'id' => $s->id,
                'order' => $s->stop_order,
                'name' => $s->stop->name,
                'lat' => $s->stop->latitude,
                'lng' => $s->stop->longitude,
                'scheduled' => $s->scheduledAt()?->format('g:i A'),
                'expected' => $expected?->format('g:i A'),
                'arrived' => $s->arrived_at?->format('g:i A'),
                'delay' => $s->delay_minutes,
                'state' => $s->arrived_at ? 'reached' : ($next?->is($s) ? 'next' : 'upcoming'),
                'stops_away' => $this->stopsAway($trip, $s),
            ];
        })->values();

        return [
            'trip' => [
                'id' => $trip->id,
                'status' => $trip->status,
                'route' => $trip->route->name,
                'shift' => $trip->shift,
                'vehicle' => $trip->vehicle->registration_number,
                'driver' => $trip->driver?->name,
                'started_at' => $trip->started_at?->format('g:i A'),
            ],
            'delay_minutes' => $delay,
            'current_stop' => $current ? ['name' => $current->stop->name, 'order' => $current->stop_order, 'arrived' => $current->arrived_at->format('g:i A')] : null,
            'next_stop' => $next ? ['name' => $next->stop->name, 'order' => $next->stop_order, 'expected' => $times[$next->id]?->format('g:i A')] : null,
            'stops_total' => $trip->tripStops->count(),
            'stops_reached' => $trip->tripStops->whereNotNull('arrived_at')->count(),
            'location' => $this->location($trip, $now),
            'trail' => $this->trail($trip),
            'path' => ($legs = $this->roadLegs($trip)) ? array_merge(...$legs) : null,
            'stops' => $stops,
            'children' => $this->children($trip, $viewer, $times),
            'refresh_seconds' => config('transport.tracking.refresh_seconds'),
            'generated_at' => $now->format('g:i:s A'),
        ];
    }

    public function lastReached(Trip $trip): ?TripStop
    {
        return $trip->tripStops->whereNotNull('arrived_at')->sortBy('stop_order')->last();
    }

    public function nextStop(Trip $trip): ?TripStop
    {
        return $trip->tripStops->whereNull('arrived_at')->sortBy('stop_order')->first();
    }

    /** @return array<string, mixed>|null */
    private function location(Trip $trip, CarbonImmutable $now): ?array
    {
        $ping = $trip->locationPings()->latest('recorded_at')->latest('id')->first();

        if (! $ping) {
            return null;
        }

        $age = (int) $ping->recorded_at->diffInSeconds($now, true);

        return [
            'lat' => $ping->latitude,
            'lng' => $ping->longitude,
            'speed_kmh' => $ping->speed_kmh !== null ? round($ping->speed_kmh) : null,
            'recorded_at' => $ping->recorded_at->format('g:i:s A'),
            'age_seconds' => $age,
            'live' => $trip->status === Trip::STATUS_IN_PROGRESS && $age <= config('transport.tracking.stale_after_seconds'),
        ];
    }

    /** @return list<array{0: float, 1: float}> */
    private function trail(Trip $trip): array
    {
        return $trip->locationPings()
            ->latest('recorded_at')->latest('id')
            ->limit(config('transport.tracking.trail_length'))
            ->get(['latitude', 'longitude'])
            ->reverse()
            ->map(fn (LocationPing $p) => [$p->latitude, $p->longitude])
            ->values()
            ->all();
    }

    /**
     * A guardian's own children riding this trip, with their stop's progress.
     *
     * @return list<array<string, mixed>>
     */
    private function children(Trip $trip, User $viewer, $times): array
    {
        if (! $viewer->hasRole(User::ROLE_GUARDIAN) || ! $viewer->guardian) {
            return [];
        }

        return $viewer->guardian->students()
            ->where('students.route_id', $trip->route_id)
            ->whereIn('students.status', [Student::STATUS_ACTIVE, Student::STATUS_SUSPENDED])
            ->orderBy('students.name')
            ->get()
            ->map(function (Student $student) use ($trip, $times) {
                $tripStop = $trip->tripStops->firstWhere('stop_id', $student->stop_id);

                return [
                    'name' => $student->name,
                    'suspended' => $student->isSuspended(),
                    'stop' => $tripStop?->stop->name,
                    'stop_id' => $tripStop?->id,
                    'stops_away' => $tripStop ? $this->stopsAway($trip, $tripStop) : null,
                    'expected' => $tripStop ? $times[$tripStop->id]?->format('g:i A') : null,
                    'reached' => (bool) $tripStop?->arrived_at,
                ];
            })
            ->values()
            ->all();
    }
}
