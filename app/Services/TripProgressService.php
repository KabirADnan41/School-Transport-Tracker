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
    /**
     * Minutes the bus is currently running late (never negative).
     *
     * It is the larger of the delay at the last stop reached and how far past
     * its scheduled time the next stop already is.
     */
    public function currentDelay(Trip $trip, ?CarbonInterface $now = null): int
    {
        if (! in_array($trip->status, [Trip::STATUS_SCHEDULED, Trip::STATUS_IN_PROGRESS], true)) {
            return max(0, (int) $this->lastReached($trip)?->delay_minutes);
        }

        $now = CarbonImmutable::instance($now ?? now());
        $delay = (int) $this->lastReached($trip)?->delay_minutes;

        $next = $this->nextStop($trip);
        $scheduled = $next?->scheduledAt();

        if ($scheduled && $now->greaterThan($scheduled)) {
            $delay = max($delay, (int) $scheduled->diffInMinutes($now));
        }

        return max(0, $delay);
    }

    /** Expected arrival at a stop: the actual time if reached, otherwise scheduled + current delay. */
    public function expectedAt(TripStop $tripStop, int $delay): ?CarbonImmutable
    {
        if ($tripStop->arrived_at) {
            return CarbonImmutable::instance($tripStop->arrived_at);
        }

        return $tripStop->scheduledAt()?->addMinutes($delay);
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

        $stops = $trip->tripStops->map(function (TripStop $s) use ($trip, $delay, $next, $running) {
            $expected = $running || $s->arrived_at ? $this->expectedAt($s, $delay) : null;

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
            'next_stop' => $next ? ['name' => $next->stop->name, 'order' => $next->stop_order, 'expected' => $this->expectedAt($next, $delay)?->format('g:i A')] : null,
            'stops_total' => $trip->tripStops->count(),
            'stops_reached' => $trip->tripStops->whereNotNull('arrived_at')->count(),
            'location' => $this->location($trip, $now),
            'trail' => $this->trail($trip),
            'stops' => $stops,
            'children' => $this->children($trip, $viewer, $delay),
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
    private function children(Trip $trip, User $viewer, int $delay): array
    {
        if (! $viewer->hasRole(User::ROLE_GUARDIAN) || ! $viewer->guardian) {
            return [];
        }

        return $viewer->guardian->students()
            ->where('students.route_id', $trip->route_id)
            ->whereIn('students.status', [Student::STATUS_ACTIVE, Student::STATUS_SUSPENDED])
            ->orderBy('students.name')
            ->get()
            ->map(function (Student $student) use ($trip, $delay) {
                $tripStop = $trip->tripStops->firstWhere('stop_id', $student->stop_id);

                return [
                    'name' => $student->name,
                    'suspended' => $student->isSuspended(),
                    'stop' => $tripStop?->stop->name,
                    'stop_id' => $tripStop?->id,
                    'stops_away' => $tripStop ? $this->stopsAway($trip, $tripStop) : null,
                    'expected' => $tripStop ? $this->expectedAt($tripStop, $delay)?->format('g:i A') : null,
                    'reached' => (bool) $tripStop?->arrived_at,
                ];
            })
            ->values()
            ->all();
    }
}
