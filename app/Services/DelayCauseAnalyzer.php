<?php

namespace App\Services;

use App\Models\Incident;
use App\Models\LocationPing;
use App\Models\StaffAssignment;
use App\Models\Trip;
use App\Models\TripStop;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Works out the most likely reasons a bus is late, using only data the
 * system already has: trip start time, earlier stops, GPS pings, the
 * pre-trip checklist, incidents, vehicle swaps and past trips.
 *
 * Each cause is ['code', 'label', 'detail', 'confidence'] where confidence
 * is high | medium | low. The list is sorted with the most likely first.
 */
class DelayCauseAnalyzer
{
    private const CONFIDENCE_WEIGHT = ['high' => 3, 'medium' => 2, 'low' => 1];

    /** @var list<array{code: string, label: string, detail: string, confidence: string}> */
    private array $causes = [];

    /**
     * @return list<array{code: string, label: string, detail: string, confidence: string}>
     */
    public function analyze(TripStop $tripStop, int $delayMinutes, CarbonInterface $now): array
    {
        $this->causes = [];

        $tripStop->loadMissing(['stop', 'trip.route', 'trip.vehicle', 'trip.checklist', 'trip.tripStops.stop']);
        $trip = $tripStop->trip;
        $trip->tripStops->each->setRelation('trip', $trip);

        if ($trip->status === Trip::STATUS_SCHEDULED) {
            $this->checkNotStarted($trip);
        } else {
            $this->checkLateStart($trip, $delayMinutes);
        }

        $segmentStart = $this->checkEarlierStops($trip, $tripStop, $delayMinutes);
        $this->checkTraffic($trip, $tripStop, $segmentStart, $now);
        $this->checkGps($trip, $tripStop, $now);
        $this->checkVehicleSwap($trip);
        $this->checkIncidents($trip);
        $this->checkRecurring($trip, $tripStop);

        if ($this->causes === []) {
            $this->add('unknown', 'No clear cause found',
                'Nothing in the trip data explains this delay yet. Contact the driver for details.', 'low');
        }

        usort($this->causes, fn (array $a, array $b) => self::CONFIDENCE_WEIGHT[$b['confidence']] <=> self::CONFIDENCE_WEIGHT[$a['confidence']]);

        return $this->causes;
    }

    private function checkNotStarted(Trip $trip): void
    {
        $first = $trip->tripStops->first();
        $due = $first?->scheduledAt()?->format('g:i A') ?? 'its scheduled time';

        $this->add('not_started', 'Trip has not started',
            "No start has been recorded and the first pickup was due at {$due}. The driver may be late or the crew unavailable.", 'high');

        $checklist = $trip->checklist;

        if ($checklist && ! $checklist->passed) {
            $this->add('checklist_failed', 'Pre-trip checklist failed',
                'Failed items: '.implode(', ', $checklist->failedItems()).'. The bus may be held for repairs.', 'high');
        } elseif (! $checklist && config('transport.require_checklist')) {
            $this->add('checklist_missing', 'Pre-trip checklist not submitted',
                'The trip cannot start until the driver completes the safety checklist.', 'medium');
        }
    }

    private function checkLateStart(Trip $trip, int $delayMinutes): void
    {
        $firstDue = $trip->tripStops->first()?->scheduledAt();

        if (! $trip->started_at || ! $firstDue) {
            return;
        }

        $lateBy = (int) $firstDue->diffInMinutes($trip->started_at, false);

        if ($lateBy >= 5) {
            $this->add('late_start', 'Trip started late',
                "The trip started {$lateBy} min after the first scheduled pickup ({$firstDue->format('g:i A')}).",
                $lateBy >= $delayMinutes * 0.6 ? 'high' : 'medium');
        }
    }

    /**
     * Compares this delay with the last stop already reached.
     *
     * @return CarbonInterface|null when the current leg of the journey began
     */
    private function checkEarlierStops(Trip $trip, TripStop $tripStop, int $delayMinutes): ?CarbonInterface
    {
        $previous = $trip->tripStops
            ->filter(fn (TripStop $s) => $s->stop_order < $tripStop->stop_order && $s->arrived_at !== null)
            ->last();

        if ($previous && $previous->delay_minutes !== null) {
            $threshold = config('transport.delay.alert_minutes');
            $carried = max(0, $previous->delay_minutes);
            $lost = $delayMinutes - $carried;
            $from = $previous->stop->name;
            $to = $tripStop->stop->name;

            if ($carried >= $threshold && $lost < 5) {
                $this->add('carried_over', 'Delay carried over from an earlier stop',
                    "The bus was already {$carried} min late at {$from} and has lost little time since.", 'high');
            } elseif ($lost >= 5) {
                $this->add('segment_loss', 'Time lost between stops',
                    "The bus lost {$lost} min between {$from} and {$to}.",
                    $carried >= $threshold ? 'medium' : 'high');
            }
        }

        return $previous?->arrived_at ?? $trip->started_at;
    }

    private function checkTraffic(Trip $trip, TripStop $tripStop, ?CarbonInterface $segmentStart, CarbonInterface $now): void
    {
        if (! $segmentStart) {
            return;
        }

        $pings = LocationPing::query()
            ->where('trip_id', $trip->id)
            ->whereBetween('recorded_at', [$segmentStart, $tripStop->arrived_at ?? $now])
            ->orderBy('recorded_at')
            ->get();

        $withSpeed = $pings->whereNotNull('speed_kmh');

        if ($withSpeed->count() >= 3) {
            $average = round($withSpeed->avg('speed_kmh'), 1);
            $slow = config('transport.delay.slow_speed_kmh');

            if ($average < $slow) {
                $this->add('slow_traffic', 'Heavy traffic',
                    "The bus averaged {$average} km/h on the way to {$tripStop->stop->name}.",
                    $average < $slow / 2 ? 'high' : 'medium');
            }
        }

        $stationarySeconds = 0;

        foreach ($pings->values() as $i => $ping) {
            $next = $pings->values()->get($i + 1);

            if ($next && $ping->speed_kmh !== null && $next->speed_kmh !== null && $ping->speed_kmh < 2 && $next->speed_kmh < 2) {
                $stationarySeconds += $ping->recorded_at->diffInSeconds($next->recorded_at);
            }
        }

        $stationary = (int) round($stationarySeconds / 60);

        if ($stationary >= 5) {
            $this->add('stationary', 'Bus stood still for a long time',
                "The bus was stationary for about {$stationary} min on the way to {$tripStop->stop->name} (breakdown, roadblock or a long wait at a stop).",
                'medium');
        }
    }

    private function checkGps(Trip $trip, TripStop $tripStop, CarbonInterface $now): void
    {
        if ($trip->status !== Trip::STATUS_IN_PROGRESS || $tripStop->arrived_at !== null) {
            return;
        }

        $lastPing = LocationPing::query()->where('trip_id', $trip->id)->latest('recorded_at')->first();

        if (! $lastPing) {
            $this->add('no_gps', 'No GPS data',
                'No location updates have been received for this trip, so the bus position is unknown.', 'medium');

            return;
        }

        $silentFor = (int) $lastPing->recorded_at->diffInMinutes($now);

        if ($silentFor >= config('transport.delay.gps_gap_minutes')) {
            $this->add('gps_gap', 'GPS signal lost',
                "The last location update was {$silentFor} min ago. The driver's phone may be offline.", 'low');
        }
    }

    private function checkVehicleSwap(Trip $trip): void
    {
        $assignedVehicleId = StaffAssignment::query()
            ->active()
            ->where('route_id', $trip->route_id)
            ->where('shift', $trip->shift)
            ->value('vehicle_id');

        if ($assignedVehicleId && (int) $assignedVehicleId !== (int) $trip->vehicle_id) {
            $this->add('vehicle_swap', 'Replacement vehicle',
                "{$trip->vehicle->registration_number} is running instead of the bus normally assigned to this route.", 'medium');
        }
    }

    private function checkIncidents(Trip $trip): void
    {
        Incident::query()
            ->where('trip_id', $trip->id)
            ->whereIn('status', [Incident::STATUS_OPEN, Incident::STATUS_IN_PROGRESS])
            ->get()
            ->each(fn (Incident $incident) => $this->add('incident', 'Incident reported on this trip',
                Str::headline($incident->category).': '.Str::limit($incident->description, 100), 'high'));
    }

    private function checkRecurring(Trip $trip, TripStop $tripStop): void
    {
        $pastTripIds = Trip::query()
            ->where('route_id', $trip->route_id)
            ->where('shift', $trip->shift)
            ->whereDate('trip_date', '<', $trip->trip_date->toDateString())
            ->orderByDesc('trip_date')
            ->limit(10)
            ->pluck('id');

        if ($pastTripIds->count() < 3) {
            return;
        }

        $lateVisits = TripStop::query()
            ->whereIn('trip_id', $pastTripIds)
            ->where('stop_id', $tripStop->stop_id)
            ->where('delay_minutes', '>=', config('transport.delay.alert_minutes'))
            ->get();

        if ($lateVisits->count() >= config('transport.delay.recurring_count')) {
            $average = (int) round($lateVisits->avg('delay_minutes'));

            $this->add('recurring', 'Recurring delay at this stop',
                "{$tripStop->stop->name} was late on {$lateVisits->count()} of the last {$pastTripIds->count()} trips (average {$average} min). The timetable for this stop may be too tight.",
                'medium');
        }
    }

    private function add(string $code, string $label, string $detail, string $confidence): void
    {
        $this->causes[] = compact('code', 'label', 'detail', 'confidence');
    }
}
