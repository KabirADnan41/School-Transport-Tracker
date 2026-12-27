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

    /**
     * Allow an attendant on an active trip to mark a route student as boarded on the van
     * when boarding records have not yet been initialized for the trip.
     */
    public function markBoardedOnVan(Trip $trip, Student $student, User $actor): BoardingEvent
    {
        if ((int) $student->provider_id !== (int) $trip->provider_id || (int) $student->route_id !== (int) $trip->route_id) {
            throw new DomainException('This student is not assigned to this route.');
        }

        if ($student->isSuspended()) {
            throw new DomainException('Suspended students cannot board the van.');
        }

        return DB::transaction(function () use ($trip, $student, $actor) {
            // Status is read under the lock: the trip may have been closed since the page was loaded.
            $trip = $this->lockTrip($trip->id);

            if ($trip->status !== Trip::STATUS_IN_PROGRESS) {
                throw new DomainException('Start the trip before boarding students onto the van.');
            }

            $event = BoardingEvent::query()
                ->where('trip_id', $trip->id)
                ->where('student_id', $student->id)
                ->lockForUpdate()
                ->first();

            if ($event) {
                if ($event->boarding_status === BoardingEvent::BOARDING_BOARDED) {
                    return $event;
                }

                if ($event->handover_status !== BoardingEvent::HANDOVER_PENDING) {
                    throw new DomainException('Handover status has already been updated for this student.');
                }

                $event->update([
                    'boarding_status' => BoardingEvent::BOARDING_BOARDED,
                    'boarded_at' => now(),
                    'stop_id' => $event->stop_id ?? $student->stop_id,
                    'attendant_id' => $actor->id,
                ]);

                return $event;
            }

            return BoardingEvent::create([
                'trip_id' => $trip->id,
                'student_id' => $student->id,
                'stop_id' => $student->stop_id,
                'attendant_id' => $actor->id,
                'boarding_status' => BoardingEvent::BOARDING_BOARDED,
                'handover_status' => BoardingEvent::HANDOVER_PENDING,
                'boarded_at' => now(),
            ]);
        }, 3); // retried: InnoDB can deadlock two inserts that both locked a missing row
    }

    private function lockTrip(int $tripId): Trip
    {
        return Trip::query()->lockForUpdate()->findOrFail($tripId);
    }
}
