<?php

namespace App\Services;

use App\Models\Alert;
use App\Models\AuthorizedPickup;
use App\Models\BoardingEvent;
use App\Models\Student;
use App\Models\Trip;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * SRS F15: Unattended drop exception.
 *
 * When no authorized person is at the stop, the attendant marks "no one at stop":
 * the child stays on the van, dispatchers and guardians are alerted, and the case
 * stays open until the final handover is recorded by the attendant or dispatcher.
 */
class HandoverService
{
    public function __construct(private NotificationService $notifier, private ReconciliationService $reconciliation) {}

    public function markUnattended(BoardingEvent $event, User $actor, ?string $note = null): BoardingEvent
    {
        $cleanNote = $note !== null && trim($note) !== '' ? trim($note) : null;

        return DB::transaction(function () use ($event, $actor, $cleanNote) {
            // Trip row first, then the child's record: the same order everywhere, so no deadlocks.
            $this->lockTrip($event->trip_id);
            $locked = BoardingEvent::query()->lockForUpdate()->findOrFail($event->id);
            $locked->loadMissing(['trip.route', 'student.stop', 'stop']);
            $trip = $locked->trip;

            if ($trip->status !== Trip::STATUS_IN_PROGRESS) {
                throw new DomainException('Start the trip before marking no one at stop.');
            }

            if ($locked->boarding_status !== BoardingEvent::BOARDING_BOARDED) {
                throw new DomainException('Only a child who boarded the van can be marked as no one at stop.');
            }

            if ($locked->handover_status === BoardingEvent::HANDOVER_VERIFIED || $locked->dropped_off_at !== null) {
                throw new DomainException('Handover has already been recorded for this child.');
            }

            if ($locked->handover_status === BoardingEvent::HANDOVER_UNATTENDED) {
                throw new DomainException('This child is already marked as unattended (no one at stop).');
            }

            $locked->update([
                'handover_status' => BoardingEvent::HANDOVER_UNATTENDED,
                'dropped_off_at' => null,
                'unattended_marked_at' => now(),
                'unattended_marked_by' => $actor->id,
                'unattended_note' => $cleanNote,
            ]);

            $stopName = $locked->stop?->name ?? $locked->student->stop?->name ?? 'designated stop';
            $message = "No authorized person at {$stopName} for {$locked->student->name} "
                ."({$trip->route->name}, {$trip->shift}). Child remains on the van pending final handover.";

            if ($cleanNote !== null) {
                $message .= " Note: {$cleanNote}";
            }

            $existingAlert = Alert::query()
                ->where('boarding_event_id', $locked->id)
                ->where('type', Alert::TYPE_UNATTENDED_DROP)
                ->where('status', '!=', Alert::STATUS_RESOLVED)
                ->first();

            if (! $existingAlert) {
                Alert::create([
                    'provider_id' => $trip->provider_id,
                    'trip_id' => $trip->id,
                    'boarding_event_id' => $locked->id,
                    'type' => Alert::TYPE_UNATTENDED_DROP,
                    'severity' => Alert::SEVERITY_CRITICAL,
                    'status' => Alert::STATUS_OPEN,
                    'message' => $message,
                ]);
            }

            $this->notifier->send(
                $this->notifier->dispatchersOf($trip->provider_id),
                'unattended_drop',
                "Unattended drop: {$locked->student->name}",
                $message,
            );

            $this->notifier->send(
                $this->notifier->guardianUsersOf([$locked->student]),
                'unattended_drop',
                "No one at stop for {$locked->student->name}",
                "No authorized person was at {$stopName} to receive {$locked->student->name} on {$trip->route->name}. "
                .'Your child remains safely on the van until final handover is recorded.',
            );

            return $locked;
        });
    }

    public function recordFinalHandover(
        BoardingEvent $event,
        User $actor,
        ?AuthorizedPickup $pickup = null,
        ?string $note = null,
    ): BoardingEvent {
        $cleanNote = $note !== null && trim($note) !== '' ? trim($note) : null;

        return DB::transaction(function () use ($event, $actor, $pickup, $cleanNote) {
            $trip = $this->lockTrip($event->trip_id);
            $locked = BoardingEvent::query()->lockForUpdate()->findOrFail($event->id);
            $locked->loadMissing(['trip.route', 'student', 'stop']);

            if ($locked->boarding_status !== BoardingEvent::BOARDING_BOARDED) {
                throw new DomainException('Only a child who boarded the van can be handed over.');
            }

            if ($locked->handover_status === BoardingEvent::HANDOVER_VERIFIED || $locked->dropped_off_at !== null) {
                throw new DomainException('Handover has already been recorded for this child.');
            }

            if ($pickup !== null) {
                $pickup->loadMissing('guardian');
                $valid = (int) $pickup->student_id === (int) $locked->student_id
                    && $pickup->isApproved()
                    && (int) $pickup->guardian->provider_id === (int) $locked->trip->provider_id;

                if (! $valid) {
                    throw new DomainException('Choose an approved pickup person for this child.');
                }
            }

            if ($pickup === null && $cleanNote === null) {
                throw ValidationException::withMessages([
                    'handover_note' => 'Select an approved pickup person or enter a handover note.',
                ]);
            }

            $wasUnattended = $locked->handover_status === BoardingEvent::HANDOVER_UNATTENDED;

            $locked->update([
                'handover_status' => BoardingEvent::HANDOVER_VERIFIED,
                'authorized_pickup_id' => $pickup?->id,
                // Copied so the record still names who took the child after the pickup is deleted.
                'pickup_name' => $pickup?->name,
                'pickup_relation' => $pickup?->relation,
                'dropped_off_at' => now(),
                'handover_recorded_by' => $actor->id,
                'handover_note' => $cleanNote,
            ]);

            Alert::query()
                ->where('boarding_event_id', $locked->id)
                ->where('type', Alert::TYPE_UNATTENDED_DROP)
                ->where('status', '!=', Alert::STATUS_RESOLVED)
                ->get()
                ->each->resolve();

            $this->reconciliation->reconcile($trip);

            if ($wasUnattended) {
                $recipientSummary = $pickup
                    ? "{$pickup->name} ({$pickup->relation})".($cleanNote ? " — {$cleanNote}" : '')
                    : $cleanNote;

                $body = "Final handover recorded for {$locked->student->name} ({$locked->trip->route->name}) "
                    ."by {$actor->name}: {$recipientSummary}.";

                $this->notifier->send(
                    $this->notifier->dispatchersOf($locked->trip->provider_id),
                    'handover_completed',
                    "Handover recorded: {$locked->student->name}",
                    $body,
                );

                $this->notifier->send(
                    $this->notifier->guardianUsersOf([$locked->student]),
                    'handover_completed',
                    "Handover recorded for {$locked->student->name}",
                    $body,
                );
            }

            return $locked;
        });
    }

    /** The handover page's "Mark on van": the same mark, rules and notification as F11 boarding. */
    public function markBoardedOnVan(Trip $trip, Student $student, User $actor): BoardingEvent
    {
        return $this->markAttendance($trip, $student, $actor, BoardingEvent::BOARDING_BOARDED);
    }

    /**
     * SRS F11: record a child as boarded, absent or no-show and tell the guardians.
     * Repeating the current mark changes and sends nothing; a different mark is a
     * correction, allowed only while handover is still pending. Taking a boarded child
     * off the van is dispatch's correction alone, and dispatch makes no other mark, unless
     * the trip has no working attendant: then dispatch marks as the attendant would.
     * A child on this trip's roster stays on it even if moved, suspended or made inactive
     * since (boarding one who is no longer active warns dispatch).
     *
     * @param  string  $status  a key of BoardingEvent::BOARDING_MARKS
     */
    public function markAttendance(Trip $trip, Student $student, User $actor, string $status): BoardingEvent
    {
        $boarding = $status === BoardingEvent::BOARDING_BOARDED;

        if ((int) $student->provider_id !== (int) $trip->provider_id) {
            throw new DomainException('This student is not assigned to this route.');
        }

        return DB::transaction(function () use ($trip, $student, $actor, $status, $boarding) {
            // Locking the trip serialises first-time marks, which have no boarding row to lock yet.
            // Status is read under the lock: the trip may have been closed since the page was loaded.
            $locked = $this->lockTrip($trip->id)->load('route');

            if ($locked->status !== Trip::STATUS_IN_PROGRESS) {
                throw new DomainException('Children can only be marked while the trip is in progress.');
            }

            $this->reconciliation->takeRoster($locked);
            $isDispatcher = $actor->hasRole(User::ROLE_DISPATCHER);
            // Dispatch is held to corrections only while an attendant is there to do the marking.
            $correctionsOnly = $isDispatcher && $locked->hasAttendant();

            $event = BoardingEvent::query()
                ->where('trip_id', $trip->id)
                ->where('student_id', $student->id)
                ->lockForUpdate()
                ->first();

            if (! $event && (int) $student->route_id !== (int) $trip->route_id) {
                throw new DomainException('This student is not assigned to this route.');
            }

            if ($event?->boarding_status === $status) {
                return $event;
            }

            // Someone not on the roster who is not riding is never added to the trip.
            if (! $event && $student->status !== Student::STATUS_ACTIVE) {
                throw new DomainException($boarding && $student->isSuspended()
                    ? 'Suspended students cannot board the van.'
                    : 'This student is not riding at the moment.');
            }

            if ($event && ($event->handover_status !== BoardingEvent::HANDOVER_PENDING || $event->dropped_off_at !== null)) {
                throw new DomainException('Handover status has already been updated for this student.');
            }

            $takenOffVan = $event?->boarding_status === BoardingEvent::BOARDING_BOARDED;

            if ($takenOffVan && ! $isDispatcher) {
                throw new DomainException("{$student->name} is marked as boarded. Only dispatch can correct this: call them now.");
            }

            if ($correctionsOnly && ! $takenOffVan) {
                throw new DomainException('Dispatch can only correct a child who is marked as boarded.');
            }

            $correction = $event && $event->boarding_status !== BoardingEvent::BOARDING_PENDING;

            $event ??= new BoardingEvent([
                'trip_id' => $trip->id,
                'student_id' => $student->id,
                'handover_status' => BoardingEvent::HANDOVER_PENDING,
            ]);

            $event->fill([
                'boarding_status' => $status,
                // Never erased: a correction keeps the record of when the child was marked on.
                'boarded_at' => $boarding ? now() : $event->boarded_at,
                'stop_id' => $event->stop_id ?? $student->stop_id,
                'attendant_id' => $isDispatcher ? $event->attendant_id : $actor->id,
            ])->save();

            // A correction can clear a head-count mismatch: refresh or resolve the open alert.
            $this->reconciliation->reconcile($locked);

            $happened = match ($status) {
                BoardingEvent::BOARDING_BOARDED => 'boarded the van',
                BoardingEvent::BOARDING_ABSENT => 'was marked absent',
                BoardingEvent::BOARDING_NO_SHOW => 'did not show up (no-show)',
            };

            $this->notifier->send(
                $this->notifier->guardianUsersOf([$student]),
                "boarding_{$status}",
                "{$student->name}: ".BoardingEvent::BOARDING_MARKS[$status],
                ($correction ? 'Correction: ' : '')
                    ."{$student->name} {$happened} on {$locked->route->name} ({$locked->shift}), ".now()->format('j M, g:i A').'.',
            );

            if ($boarding && $student->status !== Student::STATUS_ACTIVE) {
                $this->notifier->send(
                    $this->notifier->dispatchersOf($locked->provider_id),
                    'boarding_not_active',
                    "Check: {$student->name} boarded while {$student->status}",
                    "{$actor->name} marked {$student->name}, who is {$student->status}, as boarded on {$locked->route->name} ({$locked->shift}), "
                        .now()->format('j M, g:i A').'.',
                );
            }

            if ($takenOffVan) {
                $this->notifier->send(
                    $this->notifier->dispatchersOf($locked->provider_id),
                    'boarding_corrected',
                    "Boarding corrected: {$student->name}",
                    "{$actor->name} changed {$student->name} from Boarded to ".BoardingEvent::BOARDING_MARKS[$status]
                        ." on {$locked->route->name} ({$locked->shift}), ".now()->format('j M, g:i A').'.',
                );
            }

            return $event;
        }, attempts: 3);
    }

    private function lockTrip(int $tripId): Trip
    {
        return Trip::query()->lockForUpdate()->findOrFail($tripId);
    }
}
