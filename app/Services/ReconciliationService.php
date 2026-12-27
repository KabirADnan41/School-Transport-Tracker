<?php

namespace App\Services;

use App\Models\AbsenceRequest;
use App\Models\Alert;
use App\Models\BoardingEvent;
use App\Models\Notification;
use App\Models\Student;
use App\Models\Trip;
use Illuminate\Support\Collection;

/**
 * SRS F13: the children dropped off must be the children who boarded, and every child
 * expected on the trip must have been marked boarded, absent or no-show.
 *
 * Children are compared by identity (their boarding record), never by count, and
 * the trip's records are used as they are: a child who has since been suspended or
 * moved to another route is still on this trip.
 */
class ReconciliationService
{
    public function __construct(private NotificationService $notifier) {}

    /**
     * Freeze who is expected on this trip: one pending boarding row per active child of the
     * route whose stop is on the trip. Done once, so later enrolments and route changes do
     * not alter it. The caller must hold a lock on the trip row.
     */
    public function takeRoster(Trip $trip): void
    {
        if ($trip->roster_taken_at !== null) {
            return;
        }

        Student::query()
            ->where('provider_id', $trip->provider_id)
            ->where('route_id', $trip->route_id)
            ->where('status', Student::STATUS_ACTIVE)
            ->whereIn('stop_id', $trip->tripStops()->pluck('stop_id'))
            ->get()
            ->each(fn (Student $student) => $trip->boardingEvents()->firstOrCreate(
                ['student_id' => $student->id],
                [
                    'stop_id' => $student->stop_id,
                    'boarding_status' => BoardingEvent::BOARDING_PENDING,
                    'handover_status' => BoardingEvent::HANDOVER_PENDING,
                ],
            ));

        $trip->update(['roster_taken_at' => now()]);
    }

    /**
     * undecided: expected, not marked boarded/absent/no-show, and no planned absence that day.
     * unaccounted: boarded without a verified drop-off (open unattended cases included).
     * neverBoarded: recorded as dropped off without having boarded.
     *
     * @return array{undecided: Collection<int, BoardingEvent>, unaccounted: Collection<int, BoardingEvent>, neverBoarded: Collection<int, BoardingEvent>}
     */
    public function check(Trip $trip): array
    {
        $events = $trip->boardingEvents()->with(['student.stop', 'stop'])->get()->sortBy('student.name')->values();

        $boarded = fn (BoardingEvent $e) => $e->boarding_status === BoardingEvent::BOARDING_BOARDED;
        $verified = fn (BoardingEvent $e) => $e->handover_status === BoardingEvent::HANDOVER_VERIFIED;

        $undecided = $events->reject(fn ($e) => isset(BoardingEvent::BOARDING_MARKS[$e->boarding_status]));

        if ($undecided->isNotEmpty()) {
            $excused = AbsenceRequest::query()->effectiveOn($trip->trip_date)
                ->whereIn('student_id', $undecided->pluck('student_id'))
                ->pluck('student_id');
            $undecided = $undecided->whereNotIn('student_id', $excused);
        }

        return [
            'undecided' => $undecided->values(),
            'unaccounted' => $events->filter(fn ($e) => $boarded($e) && ! ($verified($e) && $e->dropped_off_at))->values(),
            'neverBoarded' => $events->filter(fn ($e) => ! $boarded($e) && ($verified($e) || $e->dropped_off_at))->values(),
        ];
    }

    /**
     * Bring the trip's one open missing-child alert in line with its records: refresh
     * the names, or resolve it once everyone is accounted for.
     *
     * A new alert (and a dispatcher notification) only comes from an attempt to close
     * the trip: children still on the van mid-trip are normal. The caller must hold a
     * lock on the trip row, and must not roll back after a mismatch is returned.
     *
     * @return ?string what does not reconcile, or null when everything does
     */
    public function reconcile(Trip $trip, bool $closing = false): ?string
    {
        $mismatch = $this->describe($this->check($trip));

        $alert = Alert::query()
            ->where('trip_id', $trip->id)
            ->where('type', Alert::TYPE_HEADCOUNT_MISMATCH)
            ->where('status', '!=', Alert::STATUS_RESOLVED)
            ->first();

        if ($mismatch === null) {
            $alert?->resolve();

            return null;
        }

        if (! $alert && ! $closing) {
            return $mismatch;
        }

        $trip->loadMissing('route');
        $message = "{$trip->route->name} ({$trip->shift}, {$trip->trip_date->format('j M Y')}): {$mismatch}";

        $isNew = ! $alert;

        if ($alert) {
            $alert->update(['message' => $message]);
        } else {
            Alert::create([
                'provider_id' => $trip->provider_id,
                'trip_id' => $trip->id,
                'type' => Alert::TYPE_HEADCOUNT_MISMATCH,
                'severity' => Alert::SEVERITY_CRITICAL,
                'status' => Alert::STATUS_OPEN,
                'message' => $message,
            ]);
        }

        // Once per new alert or new list of names, not on every retry. The alert text is no guide:
        // a handover may have refreshed it silently. Staff only: never another family's child.
        if ($closing && ($isNew || ! Notification::query()->where('type', 'headcount_mismatch')->where('body', $message)
                ->whereIn('user_id', $this->notifier->dispatchersOf($trip->provider_id)->pluck('id'))->exists())) {
            $this->notifier->send(
                $this->notifier->dispatchersOf($trip->provider_id),
                'headcount_mismatch',
                \Illuminate\Support\Str::limit("Missing child: {$trip->route->name}", 250),
                $message,
            );
        }

        return $mismatch;
    }

    /** @param  array{undecided: Collection<int, BoardingEvent>, unaccounted: Collection<int, BoardingEvent>, neverBoarded: Collection<int, BoardingEvent>}  $result */
    private function describe(array $result): ?string
    {
        $parts = [];

        foreach (['undecided' => 'Not marked boarded, absent or no-show', 'unaccounted' => 'Boarded with no verified drop-off', 'neverBoarded' => 'Dropped off but never boarded'] as $key => $label) {
            if ($result[$key]->isNotEmpty()) {
                $parts[] = "{$label}: ".$result[$key]->pluck('student.name')->implode(', ').'.';
            }
        }

        return $parts ? implode(' ', $parts) : null;
    }
}
