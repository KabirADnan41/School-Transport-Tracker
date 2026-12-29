<?php

namespace App\Services;

use App\Models\Alert;
use App\Models\HandoverCaseNote;
use App\Models\Holiday;
use App\Models\Notification;
use App\Models\Route;
use App\Models\StaffAssignment;
use App\Models\Student;
use App\Models\Trip;
use App\Models\TripStop;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TripService
{
    /** An arrival marked within this many seconds of now is a live one: the bus is at the stop. */
    private const LIVE_ARRIVAL_SECONDS = 120;

    private const SEVERITY_ORDER = [
        Alert::SEVERITY_MINOR => 1,
        Alert::SEVERITY_MAJOR => 2,
        Alert::SEVERITY_CRITICAL => 3,
    ];

    public function __construct(
        private DelayCauseAnalyzer $analyzer,
        private NotificationService $notifier,
        private ReconciliationService $reconciliation,
    ) {}

    /**
     * Create the day's trips from every active staff assignment of the provider.
     * Nothing is created on a non-operating weekday or on one of the provider's holidays.
     * Safe to run more than once: trips that already exist are skipped, and a run
     * racing another one is absorbed by the (route, date, shift) unique key.
     * Every active route and shift that gets no trip is explained in `skipped`.
     *
     * @return array{created: list<Trip>, skipped: list<string>}
     */
    public function generateDailyTrips(int $providerId, CarbonInterface $tripDate): array
    {
        $date = CarbonImmutable::parse($tripDate->toDateString());
        $result = ['created' => [], 'skipped' => []];

        if (! in_array($date->dayOfWeek, config('transport.operating_days'), true)) {
            $result['skipped'][] = "{$date->format('l, j M Y')} is not an operating day.";

            return $result;
        }

        // Each provider keeps its own holiday calendar; another provider's holidays never apply.
        if ($holiday = Holiday::forProviderOn($providerId, $date)) {
            $result['skipped'][] = "{$date->format('l, j M Y')} is a holiday ({$holiday->name}); no trips were generated.";

            return $result;
        }

        $assignments = StaffAssignment::query()
            ->active()
            ->whereHas('route', fn ($q) => $q->where('provider_id', $providerId)->where('is_active', true))
            ->with(['route.routeStops', 'vehicle', 'driver', 'attendant'])
            ->orderBy('route_id')
            ->get();

        foreach ($assignments as $assignment) {
            $label = "{$assignment->route->name} ({$assignment->shift})";

            if ($assignment->vehicle->provider_id !== $providerId
                || $assignment->driver?->provider_id !== $providerId
                || ($assignment->attendant !== null && $assignment->attendant->provider_id !== $providerId)) {
                $result['skipped'][] = "{$label}: the assigned vehicle, driver or attendant belongs to another provider.";
                continue;
            }

            $exists = Trip::query()
                ->where('route_id', $assignment->route_id)
                ->where('shift', $assignment->shift)
                ->whereDate('trip_date', $date->toDateString())
                ->exists();

            if ($exists) {
                $result['skipped'][] = "{$label}: already scheduled.";
                continue;
            }

            if (! $assignment->vehicle->isFitnessValid($date)) {
                $result['skipped'][] = "{$label}: vehicle {$assignment->vehicle->registration_number} is not fit to run.";
                $this->raiseVehicleUnfitAlert($providerId, $assignment, $date);
                continue;
            }

            if (! $assignment->driver?->is_active) {
                $result['skipped'][] = "{$label}: the assigned driver is inactive.";
                continue;
            }

            if (! $assignment->attendant?->is_active || ! $assignment->attendant->hasRole(User::ROLE_ATTENDANT)) {
                $result['skipped'][] = "{$label}: no working attendant is assigned.";
                $this->notifyAttendantMissing($providerId, $assignment, $date);
                continue;
            }

            if ($assignment->route->routeStops->isEmpty()) {
                $result['skipped'][] = "{$label}: the route has no stops.";
                continue;
            }

            try {
                $result['created'][] = DB::transaction(fn () => $this->createTrip($providerId, $assignment, $date));
            } catch (UniqueConstraintViolationException) {
                // A concurrent run inserted this route/date/shift after our check; its trip stands.
                $result['skipped'][] = "{$label}: already scheduled.";
            }
        }

        array_push($result['skipped'], ...$this->unassignedShiftReasons($providerId, $assignments));

        return $result;
    }

    /** Once per route, shift and date: running the day's generation again must not repeat it. */
    private function notifyAttendantMissing(int $providerId, StaffAssignment $assignment, CarbonImmutable $date): void
    {
        // Shortened so that shift and date, which tell notifications apart, always fit the column.
        $route = Str::limit($assignment->route->name, 180);
        $title = "No attendant: {$route} ({$assignment->shift}), {$date->format('j M Y')}";
        $dispatchers = $this->notifier->dispatchersOf($providerId);

        if (Notification::query()->where('type', 'crew_missing')->where('title', $title)->whereIn('user_id', $dispatchers->pluck('id'))->exists()) {
            return;
        }

        $this->notifier->send(
            $dispatchers,
            'crew_missing',
            $title,
            "No trip was created because no working attendant is assigned. Update the crew on the Staff page, then generate trips again.",
        );
    }

    /**
     * Active routes with no active staff assignment for a shift cannot get a trip;
     * say so instead of silently producing nothing.
     *
     * @param  Collection<int, StaffAssignment>  $assignments  the provider's active assignments
     * @return list<string>
     */
    private function unassignedShiftReasons(int $providerId, Collection $assignments): array
    {
        $assigned = $assignments->mapWithKeys(fn (StaffAssignment $a) => [$a->route_id.'|'.$a->shift => true]);
        $reasons = [];

        $routes = Route::query()
            ->where('provider_id', $providerId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        foreach ($routes as $route) {
            foreach (config('transport.shifts') as $shift) {
                if (! $assigned->has($route->id.'|'.$shift)) {
                    $reasons[] = "{$route->name} ({$shift}): no active staff assignment for this shift, so no trip can be created.";
                }
            }
        }

        return $reasons;
    }

    public function startTrip(Trip $trip, ?CarbonInterface $at = null): void
    {
        DB::transaction(function () use ($trip, $at) {
            // Locked so two starts cannot race and the roster is taken once.
            $locked = Trip::query()->lockForUpdate()->findOrFail($trip->id);

            $at ??= now();

            $problem = match (true) {
                $locked->status !== Trip::STATUS_SCHEDULED => 'Only a scheduled trip can be started.',
                ! $locked->trip_date->isSameDay($at) => "This trip is dated {$locked->trip_date->format('j M Y')}; it can only start on its own date.",
                ! $locked->vehicle->isFitnessValid($at) => "Vehicle {$locked->vehicle->registration_number} cannot run: it is not active or its fitness certificate has expired.",
                ! $locked->canStart($at) => 'The pre-trip checklist must pass today before this trip can start.',
                ! $locked->hasAttendant() => 'This trip has no working attendant. A dispatcher must assign one before it can start.',
                default => null,
            };

            if ($problem !== null) {
                throw new DomainException($problem);
            }

            $locked->update(['status' => Trip::STATUS_IN_PROGRESS, 'started_at' => $at]);
            $this->reconciliation->takeRoster($locked);
        });

        $trip->refresh();
    }

    /**
     * Put a replacement attendant on a scheduled or running trip that has no working one (F3).
     * Releases no one: handover still goes through F14.
     */
    public function assignReplacementAttendant(Trip $trip, int $attendantId, User $actor, ?string $reason = null): User
    {
        return DB::transaction(function () use ($trip, $attendantId, $actor, $reason) {
            $locked = Trip::query()->lockForUpdate()->findOrFail($trip->id);
            // Locked so one person cannot be put on two trips at once.
            $attendant = User::query()
                ->where('provider_id', $locked->provider_id)
                ->where('role', User::ROLE_ATTENDANT)
                ->where('is_active', true)
                ->lockForUpdate()
                ->find($attendantId);
            $open = [Trip::STATUS_SCHEDULED, Trip::STATUS_IN_PROGRESS];

            $problem = match (true) {
                ! in_array($locked->status, $open, true) => 'This trip is already over.',
                $locked->hasAttendant() => 'This trip already has a working attendant.',
                $attendant === null => 'Choose an active attendant.',
                Trip::query()
                    ->where('attendant_id', $attendant->id)
                    ->whereDate('trip_date', $locked->trip_date->toDateString())
                    ->where('shift', $locked->shift)
                    ->whereIn('status', $open)
                    ->exists() => "{$attendant->name} is already on another trip in this shift.",
                default => null,
            };

            if ($problem !== null) {
                throw ValidationException::withMessages(['attendant_id' => $problem]);
            }

            $locked->update(['attendant_id' => $attendant->id]);

            HandoverCaseNote::create([
                'trip_id' => $locked->id,
                'user_id' => $actor->id,
                'note' => "Replacement attendant assigned: {$attendant->name}.".($reason ? " Reason: {$reason}" : ''),
            ]);

            return $attendant;
        });
    }

    /**
     * Close a running trip. It stays open while the head count does not reconcile (SRS F13).
     */
    public function completeTrip(Trip $trip, ?CarbonInterface $at = null): void
    {
        $mismatch = DB::transaction(function () use ($trip, $at) {
            // Locked so no child can board between the head count and the close.
            $locked = Trip::query()->lockForUpdate()->findOrFail($trip->id);

            if (! $locked->canClose()) {
                throw new DomainException('Mark every stop as reached before ending the trip.');
            }

            // A trip that never got its roster takes it now, so missing records cannot pass as success.
            $this->reconciliation->takeRoster($locked);
            $mismatch = $this->reconciliation->reconcile($locked, closing: true);

            if ($mismatch === null) {
                $locked->update(['status' => Trip::STATUS_COMPLETED, 'ended_at' => $at ?? now()]);
            }

            return $mismatch;
        });

        // Thrown after the commit: inside the transaction it would roll the alert back.
        if ($mismatch !== null) {
            throw new DomainException("Trip not closed. {$mismatch} Mark every child and record each drop-off, then end the trip again.");
        }

        $trip->refresh();
    }

    /**
     * Record that the bus reached a stop and raise a delay alert if it was late.
     */
    public function recordStopArrival(TripStop $tripStop, ?CarbonInterface $at = null, ?CarbonInterface $now = null): ?Alert
    {
        // Locked, so two phones marking the same stop at once cannot both succeed.
        return DB::transaction(function () use ($tripStop, $at, $now) {
            TripStop::query()->lockForUpdate()->find($tripStop->id);
            $tripStop->refresh();

            return $this->markArrivedLocked($tripStop, $at, $now);
        });
    }

    private function markArrivedLocked(TripStop $tripStop, ?CarbonInterface $at, ?CarbonInterface $now): ?Alert
    {
        $trip = $tripStop->trip;

        if ($trip->status !== Trip::STATUS_IN_PROGRESS) {
            throw new DomainException('Start the trip before marking stops as reached.');
        }

        if ($tripStop->arrived_at !== null) {
            throw new DomainException('This stop has already been marked as reached.');
        }

        $now = CarbonImmutable::instance($now ?? now());
        $at = CarbonImmutable::instance($at ?? $now);

        $this->assertPlausibleArrival($tripStop, $at, $now);

        $scheduled = $tripStop->scheduledAt();

        $tripStop->update([
            'arrived_at' => $at,
            // Positive = late, negative = early.
            'delay_minutes' => $scheduled ? (int) $scheduled->diffInMinutes($at, false) : null,
        ]);

        $this->placeBusAtStop($tripStop, $at, $now);

        return $this->checkAndRaiseDelayAlert($tripStop, $at);
    }

    /**
     * Pressing "Arrived" puts the bus on that stop on every map straight away, rather than wherever
     * the last GPS fix happened to be. Skipped for an arrival reported late (a phone call about
     * a stop passed minutes ago): the bus has moved on since.
     */
    private function placeBusAtStop(TripStop $tripStop, CarbonImmutable $at, CarbonImmutable $now): void
    {
        $trip = $tripStop->trip;
        $stop = $tripStop->stop;

        if ($trip->driver_id === null || $stop?->latitude === null || $stop?->longitude === null
            || $at->diffInSeconds($now, true) > self::LIVE_ARRIVAL_SECONDS) {
            return;
        }

        $trip->locationPings()->create([
            'driver_id' => $trip->driver_id,
            'latitude' => $stop->latitude,
            'longitude' => $stop->longitude,
            'speed_kmh' => 0,
            'recorded_at' => $now,
        ]);
    }

    /**
     * A bus reaches its stops in order, never in the future, and never before
     * the trip started or before the stop it reached last.
     */
    private function assertPlausibleArrival(TripStop $tripStop, CarbonImmutable $at, CarbonImmutable $now): void
    {
        $trip = $tripStop->trip;

        $skipped = $trip->tripStops()
            ->where('stop_order', '<', $tripStop->stop_order)
            ->whereNull('arrived_at')
            ->with('stop')
            ->orderBy('stop_order')
            ->first();

        if ($skipped) {
            throw new DomainException("Mark {$skipped->stop->name} as reached first: stops are reached in order.");
        }

        if ($at->startOfMinute()->greaterThan($now->startOfMinute())) {
            throw new DomainException('The arrival time cannot be in the future.');
        }

        if ($trip->started_at && $at->startOfMinute()->lessThan(CarbonImmutable::instance($trip->started_at)->startOfMinute())) {
            throw new DomainException("The trip started at {$trip->started_at->format('g:i A')}, so the bus cannot have arrived earlier.");
        }

        $previous = $trip->tripStops()->where('stop_order', '<', $tripStop->stop_order)->whereNotNull('arrived_at')->orderByDesc('stop_order')->first();

        if ($previous && $at->startOfMinute()->lessThan(CarbonImmutable::instance($previous->arrived_at)->startOfMinute())) {
            throw new DomainException("The bus reached the previous stop at {$previous->arrived_at->format('g:i A')}, so it cannot have arrived here earlier.");
        }
    }

    /**
     * Fix a stop's arrival time (e.g. the driver tapped "Arrived" late). The
     * stop's delay is recalculated, and with it the expected time of every
     * stop after it. A larger delay can raise or escalate an alert.
     */
    public function correctStopArrival(TripStop $tripStop, CarbonInterface $at, ?CarbonInterface $now = null): ?Alert
    {
        $trip = $tripStop->trip;
        $at = CarbonImmutable::instance($at)->startOfMinute();
        $now = CarbonImmutable::instance($now ?? now());

        if ($trip->status !== Trip::STATUS_IN_PROGRESS) {
            throw new DomainException('Arrival times can only be changed while the trip is running.');
        }

        if ($tripStop->arrived_at === null) {
            throw new DomainException('This stop has not been reached yet.');
        }

        if ($at->greaterThan($now)) {
            throw new DomainException('The arrival time cannot be in the future.');
        }

        $stops = $trip->tripStops()->whereNotNull('arrived_at')->get();
        $before = $stops->where('stop_order', '<', $tripStop->stop_order)->sortBy('stop_order')->last();
        $after = $stops->where('stop_order', '>', $tripStop->stop_order)->sortBy('stop_order')->first();

        if ($before && $at->lessThan(CarbonImmutable::instance($before->arrived_at)->startOfMinute())) {
            throw new DomainException("The bus reached the previous stop at {$before->arrived_at->format('g:i A')}, so it cannot have arrived here earlier.");
        }

        if ($after && $at->greaterThan(CarbonImmutable::instance($after->arrived_at))) {
            throw new DomainException("The bus reached the next stop at {$after->arrived_at->format('g:i A')}, so it cannot have arrived here later.");
        }

        if ($at->lessThan(CarbonImmutable::instance($trip->started_at)->startOfMinute())) {
            throw new DomainException("The trip started at {$trip->started_at->format('g:i A')}.");
        }

        $scheduled = $tripStop->scheduledAt();
        $tripStop->update([
            'arrived_at' => $at,
            'delay_minutes' => $scheduled ? (int) $scheduled->diffInMinutes($at, false) : null,
        ]);

        return $this->checkAndRaiseDelayAlert($tripStop, $now);
    }

    public function checkAndRaiseDelayAlert(TripStop $tripStop, ?CarbonInterface $now = null): ?Alert
    {
        if (! $tripStop->isDelayed()) {
            // Reached in good time (or corrected to it): a delay alert raised for this stop no longer applies.
            Alert::query()
                ->where('trip_stop_id', $tripStop->id)
                ->whereIn('status', [Alert::STATUS_OPEN, Alert::STATUS_ACKNOWLEDGED])
                ->get()
                ->each(function (Alert $alert) {
                    $alert->resolve();
                    // Closed by the system, so it may reopen if the stop is corrected back to late.
                    $alert->update(['auto_resolved' => true]);
                });

            return null;
        }

        return $this->raiseDelayAlert($tripStop, $tripStop->delay_minutes, Alert::TYPE_DELAY, $now)['alert'];
    }

    /**
     * Find buses that have not reached their next stop on time (or have not
     * started at all) and raise or escalate an alert. Runs every minute.
     *
     * @return int alerts created or escalated
     */
    public function detectOverdueStops(?CarbonInterface $now = null): int
    {
        $now = CarbonImmutable::instance($now ?? now());
        $threshold = config('transport.delay.alert_minutes');
        $count = 0;

        $trips = Trip::query()
            ->where(function ($q) use ($now) {
                $q->where('status', Trip::STATUS_IN_PROGRESS)
                    ->orWhere(fn ($q) => $q->where('status', Trip::STATUS_SCHEDULED)->whereDate('trip_date', $now->toDateString()));
            })
            ->with('tripStops')
            ->get();

        foreach ($trips as $trip) {
            $next = $trip->tripStops->first(fn (TripStop $s) => $s->arrived_at === null);
            $next?->setRelation('trip', $trip);
            $scheduled = $next?->scheduledAt();

            if (! $scheduled || ($late = (int) $scheduled->diffInMinutes($now, false)) <= $threshold) {
                continue;
            }

            $type = $trip->status === Trip::STATUS_SCHEDULED ? Alert::TYPE_LATE_START : Alert::TYPE_DELAY;

            if ($this->raiseDelayAlert($next, $late, $type, $now)['notified']) {
                $count++;
            }
        }

        return $count;
    }

    protected function createTrip(int $providerId, StaffAssignment $assignment, CarbonImmutable $date): Trip
    {
        $trip = Trip::create([
            'provider_id' => $providerId,
            'route_id' => $assignment->route_id,
            'vehicle_id' => $assignment->vehicle_id,
            'driver_id' => $assignment->driver_id,
            'attendant_id' => $assignment->attendant_id,
            'trip_date' => $date,
            'shift' => $assignment->shift,
            'status' => Trip::STATUS_SCHEDULED,
        ]);

        // Morning trips collect children in route order; afternoon trips drop them off in reverse.
        $stops = $assignment->shift === Trip::SHIFT_AFTERNOON
            ? $assignment->route->routeStops->reverse()->values()
            : $assignment->route->routeStops->values();

        foreach ($stops as $index => $routeStop) {
            $trip->tripStops()->create([
                'stop_id' => $routeStop->stop_id,
                'stop_order' => $index + 1,
                'scheduled_time' => $routeStop->scheduledTimeFor($assignment->shift),
            ]);
        }

        return $trip;
    }

    /**
     * Create or update the alert for this stop. Notifications go out only when
     * the alert is new or its severity goes up, so the every-minute check does
     * not spam anyone.
     *
     * @return array{alert: ?Alert, notified: bool}
     */
    private function raiseDelayAlert(TripStop $tripStop, int $delay, string $type, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $tripStop->loadMissing(['stop', 'trip.route']);
        $trip = $tripStop->trip;

        $severity = Alert::severityFor($delay);
        $attributes = [
            'type' => $type,
            'severity' => $severity,
            'delay_minutes' => $delay,
            'message' => $this->delayMessage($trip, $tripStop, $delay, $type),
            'causes' => $this->analyzer->analyze($tripStop, $delay, $now),
        ];

        $alert = Alert::query()->where('trip_stop_id', $tripStop->id)->first();

        if (! $alert) {
            $alert = Alert::create($attributes + [
                'provider_id' => $trip->provider_id,
                'trip_id' => $trip->id,
                'trip_stop_id' => $tripStop->id,
                'status' => Alert::STATUS_OPEN,
            ]);
            $this->notifyDelay($alert, $trip, $tripStop);

            return ['alert' => $alert, 'notified' => true];
        }

        // Closed by a person: it stays closed. Closed by a correction to on time: the bus is late again, so open it anew.
        $reopened = $alert->status === Alert::STATUS_RESOLVED && $alert->auto_resolved;

        if ($alert->status === Alert::STATUS_RESOLVED && ! $reopened) {
            return ['alert' => $alert, 'notified' => false];
        }

        $escalated = $reopened || self::SEVERITY_ORDER[$severity] > self::SEVERITY_ORDER[$alert->severity];
        $alert->update($attributes + ($reopened
            ? ['status' => Alert::STATUS_OPEN, 'acknowledged_at' => null, 'resolved_at' => null, 'auto_resolved' => false]
            : []));

        if ($escalated) {
            $this->notifyDelay($alert, $trip, $tripStop);
        }

        return ['alert' => $alert, 'notified' => $escalated];
    }

    private function delayMessage(Trip $trip, TripStop $tripStop, int $delay, string $type): string
    {
        $route = "{$trip->route->name} ({$trip->shift})";
        $stop = $tripStop->stop->name;
        $due = $tripStop->scheduledAt()?->format('g:i A');

        return match (true) {
            $type === Alert::TYPE_LATE_START => "{$route} has not started. The first pickup at {$stop} was due at {$due} and is now {$delay} min late.",
            $tripStop->arrived_at !== null => "{$route} reached {$stop} {$delay} min late (due {$due}).",
            default => "{$route} is running {$delay} min late and has not reached {$stop} yet (due {$due}).",
        };
    }

    private function notifyDelay(Alert $alert, Trip $trip, TripStop $tripStop): void
    {
        $topCause = $alert->causes[0]['label'] ?? null;
        $severity = ucfirst($alert->severity);

        $this->notifier->send(
            $this->notifier->dispatchersOf($trip->provider_id),
            'delay_alert',
            "{$severity} delay: {$trip->route->name}",
            $alert->message.($topCause ? " Most likely cause: {$topCause}." : ''),
        );

        // Guardians whose children are picked up / dropped at a stop the bus has still to reach: this one too
        // while it is only overdue, but not once it has been reached (those children are already with the bus).
        $upcomingStopIds = $trip->tripStops()
            ->where('stop_order', $tripStop->arrived_at !== null ? '>' : '>=', $tripStop->stop_order)
            ->pluck('stop_id');

        $students = Student::query()
            ->where('route_id', $trip->route_id)
            ->where('status', Student::STATUS_ACTIVE)
            ->whereIn('stop_id', $upcomingStopIds)
            ->get();

        $this->notifier->send(
            $this->notifier->guardianUsersOf($students),
            'bus_delay',
            'Your bus is running late',
            "The {$trip->route->name} bus is about {$alert->delay_minutes} min late."
                .($topCause ? " Likely reason: {$topCause}." : '')
                .' We will keep you updated.',
        );
    }

    private function raiseVehicleUnfitAlert(int $providerId, StaffAssignment $assignment, CarbonImmutable $date): void
    {
        $vehicle = $assignment->vehicle;
        $reason = $vehicle->status !== 'active'
            ? "its status is \"{$vehicle->status}\""
            : 'its fitness certificate expired on '.($vehicle->fitness_expiry_date?->format('j M Y') ?? 'an unknown date');

        $alert = Alert::firstOrCreate(
            [
                'provider_id' => $providerId,
                'type' => Alert::TYPE_VEHICLE_UNFIT,
                'message' => "No trip was created for {$assignment->route->name} ({$assignment->shift}) on {$date->format('j M Y')}: vehicle {$vehicle->registration_number} cannot run because {$reason}.",
            ],
            [
                'severity' => Alert::SEVERITY_CRITICAL,
                'status' => Alert::STATUS_OPEN,
                'causes' => [[
                    'code' => 'vehicle_unfit',
                    'label' => 'Vehicle not roadworthy',
                    'detail' => 'Renew the fitness certificate or assign a replacement vehicle, then generate trips again.',
                    'confidence' => 'high',
                ]],
            ],
        );

        if ($alert->wasRecentlyCreated) {
            $this->notifier->send($this->notifier->dispatchersOf($providerId), 'vehicle_unfit', 'Trip not scheduled', $alert->message);
        }
    }
}
