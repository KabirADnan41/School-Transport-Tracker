<?php

namespace App\Services;

use App\Models\Alert;
use App\Models\AuthorizedPickup;
use App\Models\BoardingEvent;
use App\Models\Guardian;
use App\Models\PinLockClearance;
use App\Models\Student;
use App\Models\Trip;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * SRS F14: Verified handover. A child is released only against a linked guardian's daily PIN or an
 * approved pickup person; the one exception is the assigned attendant recording a morning-trip school
 * drop-off. A note alone never releases anyone, whoever writes it.
 * Three wrong PINs in one day lock handover, on every later day too, until a dispatcher clears the lock.
 *
 * SRS F15: Unattended drop exception.
 *
 * When no authorized person is at the stop, the attendant marks "no one at stop":
 * the child stays on the van, dispatchers and guardians are alerted, and the case
 * stays open until the final handover is recorded by the attendant or dispatcher.
 * Dispatch may acknowledge the alert and add case notes; neither accounts for the child.
 */
class HandoverService
{
    private const MAX_PIN_TRIES = 3;

    public function __construct(private NotificationService $notifier, private ReconciliationService $reconciliation) {}

    /** Today's PIN, derived from the app key so that no PIN is ever stored. */
    public function pinFor(Guardian $guardian): string
    {
        $digits = (int) config('transport.handover.pin_digits');
        $hash = hash_hmac('sha256', "handover-pin|{$guardian->id}|".today()->toDateString(), (string) config('app.key'));

        return str_pad((string) (hexdec(substr($hash, 0, 12)) % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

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
        #[\SensitiveParameter] ?string $pin = null,
        bool $schoolDrop = false,
    ): BoardingEvent {
        $cleanNote = $note !== null && trim($note) !== '' ? trim($note) : null;

        $result = DB::transaction(function () use ($event, $actor, $pickup, $cleanNote, $pin, $schoolDrop) {
            // Trip row first, then the child's record, then guardians: the same order everywhere.
            $trip = $this->lockTrip($event->trip_id);
            $locked = BoardingEvent::query()->lockForUpdate()->findOrFail($event->id);
            $locked->loadMissing(['trip.route', 'student', 'stop']);

            if ($locked->boarding_status !== BoardingEvent::BOARDING_BOARDED) {
                throw new DomainException('Only a child who boarded the van can be handed over.');
            }

            if ($locked->handover_status === BoardingEvent::HANDOVER_VERIFIED || $locked->dropped_off_at !== null) {
                throw new DomainException('Handover has already been recorded for this child.');
            }

            $unattended = $locked->handover_status === BoardingEvent::HANDOVER_UNATTENDED;
            $guardian = null;

            if ($pin === null && $pickup === null && $schoolDrop) {
                // No guardian PIN or nominated pickup exists at the school gate, so a morning drop-off needs a note.
                if ($trip->shift !== Trip::SHIFT_MORNING || $trip->status !== Trip::STATUS_IN_PROGRESS
                    || ! $actor->hasRole(User::ROLE_ATTENDANT) || (int) $trip->attendant_id !== (int) $actor->id) {
                    throw new DomainException('Only the assigned attendant can record a school drop-off, on a morning trip in progress.');
                }

                // The child cannot be received at school while the bus is still on the way.
                if (! $trip->canClose()) {
                    throw new DomainException('Mark every stop as reached before recording a school drop-off.');
                }

                if ($cleanNote === null) {
                    throw ValidationException::withMessages(['handover_note' => 'Enter a note saying who received the child at school.']);
                }

                if ($this->lockGuardiansOf($locked->student)->contains->pin_locked) {
                    throw new DomainException('Handover is locked after three wrong PINs. A dispatcher must clear the lock.');
                }

                $method = BoardingEvent::METHOD_SCHOOL;
            } elseif ($pin === null && $pickup === null) {
                throw ValidationException::withMessages(['pin' => 'Enter the guardian PIN or select an approved pickup person.']);
            } else {
                if ($pickup !== null) {
                    $pickup->loadMissing('guardian');
                    $valid = (int) $pickup->student_id === (int) $locked->student_id
                        && $pickup->isApproved()
                        && (int) $pickup->guardian->provider_id === (int) $locked->trip->provider_id;

                    if (! $valid) {
                        throw new DomainException('Choose an approved pickup person for this child.');
                    }
                }

                $guardians = $this->lockGuardiansOf($locked->student);

                if ($guardians->contains->pin_locked) {
                    throw new DomainException('Handover is locked after three wrong PINs. A dispatcher must clear the lock.');
                }

                $method = BoardingEvent::METHOD_PICKUP;

                if ($pin !== null) {
                    if ($guardians->isEmpty()) {
                        throw new DomainException('No guardian is linked to this child, so there is no PIN to check.');
                    }

                    $guardian = $guardians->first(fn (Guardian $g) => hash_equals($this->pinFor($g), $pin));

                    // Returned, not thrown: an exception here would roll the attempt counter back.
                    if ($guardian === null) {
                        return $this->recordWrongPin($locked, $guardians, $actor);
                    }

                    $guardians->each->update(['failed_pin_attempts' => 0]);
                    $method = BoardingEvent::METHOD_PIN;
                }
            }

            $locked->update([
                'handover_status' => BoardingEvent::HANDOVER_VERIFIED,
                'authorized_pickup_id' => $pickup?->id,
                // Copied so the record still names who took the child after the pickup is deleted.
                'pickup_name' => $pickup?->name,
                'pickup_relation' => $pickup?->relation,
                'dropped_off_at' => now(),
                'handover_recorded_by' => $actor->id,
                'handover_note' => $cleanNote,
                'handover_method' => $method,
                'verified_guardian_id' => $guardian?->id,
            ]);

            Alert::query()
                ->where('boarding_event_id', $locked->id)
                ->where('type', Alert::TYPE_UNATTENDED_DROP)
                ->where('status', '!=', Alert::STATUS_RESOLVED)
                ->get()
                ->each->resolve();

            $this->reconciliation->reconcile($trip); // never reached on a wrong PIN, which returns above

            $recipient = match (true) {
                $guardian !== null => "{$guardian->user->name} (guardian PIN)",
                $pickup !== null => "{$pickup->name} ({$pickup->relation})",
                $method === BoardingEvent::METHOD_SCHOOL => 'school drop-off',
                default => null,
            };
            $recipientSummary = implode(' — ', array_filter([$recipient, $cleanNote]));

            $body = "Final handover recorded for {$locked->student->name} ({$locked->trip->route->name}) "
                ."by {$actor->name}: {$recipientSummary}.";

            // Dispatch only hears about releases that close an exception; guardians hear about every one.
            if ($unattended) {
                $this->notifier->send(
                    $this->notifier->dispatchersOf($locked->trip->provider_id),
                    'handover_completed',
                    "Handover recorded: {$locked->student->name}",
                    $body,
                );
            }

            // Sent once: a second release of the same record is refused above.
            $this->notifier->send(
                $this->notifier->guardianUsersOf([$locked->student]),
                'handover_completed',
                "Handover recorded for {$locked->student->name}",
                $body,
            );

            return $locked;
        }, 3); // retried: clearing a PIN lock at the same moment can deadlock; only database writes inside

        if (is_string($result)) {
            throw ValidationException::withMessages(['pin' => $result]);
        }

        return $result;
    }

    /** Dispatcher action: clear the lock on every guardian of this child, recording who and why. */
    public function clearLock(Student $student, User $actor, string $reason): void
    {
        DB::transaction(function () use ($student, $actor, $reason) {
            $guardians = $this->lockGuardiansOf($student);

            if (! $guardians->contains->pin_locked) {
                throw new DomainException('Handover is not locked for this child.');
            }

            $guardians->each->update(['failed_pin_attempts' => 0, 'pin_locked' => false]);

            $lockAlerts = Alert::query()
                ->where('provider_id', $student->provider_id)
                ->where('type', Alert::TYPE_PIN_LOCK)
                ->whereHas('boardingEvent.student.guardians', fn ($q) => $q->whereKey($guardians->modelKeys()));

            PinLockClearance::create([
                'provider_id' => $student->provider_id,
                'student_id' => $student->id,
                // The trip that raised this lock, even if someone already resolved its alert.
                'trip_id' => (clone $lockAlerts)->latest('id')->value('trip_id'),
                'cleared_by' => $actor->id,
                'reason' => $reason,
            ]);

            $lockAlerts->where('status', '!=', Alert::STATUS_RESOLVED)->get()->each->resolve();

            $this->notifier->send(
                $this->notifier->guardianUsersOf([$student]),
                'handover_unlocked',
                "Handover lock cleared for {$student->name}",
                "Your transport provider cleared the handover PIN lock for {$student->name}. This does not record a handover.",
            );
        }, attempts: 3);
    }

    /** Dispatcher's investigation note on an open unattended case. It records only: the child stays unaccounted. */
    public function addCaseNote(BoardingEvent $event, User $actor, string $note): void
    {
        if (! $event->isUnattendedOpen()) {
            throw new DomainException('Notes can only be added while the unattended case is open.');
        }

        $event->caseNotes()->create(['user_id' => $actor->id, 'note' => $note]);
    }

    /**
     * The child's guardians, row-locked in id order so that parallel guesses queue up
     * (siblings share guardians) and cannot get past three.
     *
     * @return Collection<int, Guardian>
     */
    private function lockGuardiansOf(Student $student): Collection
    {
        return Guardian::query()
            ->whereKey($student->guardians()->pluck('guardians.id')->all())
            ->where('provider_id', $student->provider_id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @param  Collection<int, Guardian>  $guardians
     * @return string the message for the attendant
     */
    private function recordWrongPin(BoardingEvent $event, Collection $guardians, User $actor): string
    {
        // The limit is per calendar day in the app timezone (Asia/Dhaka). A lock already set never gets here.
        $today = today()->toDateString();

        foreach ($guardians as $guardian) {
            $used = $guardian->pin_attempts_on === $today ? $guardian->failed_pin_attempts : 0;
            $tries = min($used + 1, self::MAX_PIN_TRIES);
            $guardian->update(['failed_pin_attempts' => $tries, 'pin_attempts_on' => $today, 'pin_locked' => $tries >= self::MAX_PIN_TRIES]);
        }

        if (! $guardians->contains->pin_locked) {
            $left = self::MAX_PIN_TRIES - $guardians->max('failed_pin_attempts');

            return "Wrong PIN. {$left} ".($left === 1 ? 'try' : 'tries').' left.';
        }

        $trip = $event->trip;
        $message = "Handover locked for {$event->student->name} ({$trip->route->name}, {$trip->shift}): "
            ."three wrong guardian PINs, last entered by {$actor->name}. A dispatcher must clear the lock on the Handover page.";

        Alert::create([
            'provider_id' => $trip->provider_id,
            'trip_id' => $trip->id,
            'boarding_event_id' => $event->id,
            'type' => Alert::TYPE_PIN_LOCK,
            'severity' => Alert::SEVERITY_CRITICAL,
            'status' => Alert::STATUS_OPEN,
            'message' => $message,
        ]);

        $this->notifier->send(
            $this->notifier->dispatchersOf($trip->provider_id),
            'handover_locked',
            "Handover locked: {$event->student->name}",
            $message,
        );

        // Sent once: a locked handover is refused before any further PIN is checked.
        $this->notifier->send(
            $this->notifier->guardianUsersOf([$event->student]),
            'handover_locked',
            "Handover locked for {$event->student->name}",
            "Three wrong handover PINs were entered for {$event->student->name} on {$trip->route->name}. "
            .'No handover has been recorded. Please contact your transport provider.',
        );

        return 'Wrong PIN three times. Handover is locked and the dispatcher has been alerted.';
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
     * Dispatch cannot take a child off the van while a guardian is PIN-locked or a pin-lock or
     * unattended alert is unresolved, and otherwise must give a reason, which is recorded.
     *
     * @param  string  $status  a key of BoardingEvent::BOARDING_MARKS
     */
    public function markAttendance(Trip $trip, Student $student, User $actor, string $status, ?string $reason = null): BoardingEvent
    {
        $reason = trim((string) $reason);
        $boarding = $status === BoardingEvent::BOARDING_BOARDED;

        if ((int) $student->provider_id !== (int) $trip->provider_id) {
            throw new DomainException('This student is not assigned to this route.');
        }

        return DB::transaction(function () use ($trip, $student, $actor, $status, $boarding, $reason) {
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

            // A suspended child may not board, even one on the roster before the suspension
            // (suspension runs after trips are built). Taking them off the van stays allowed.
            if ($boarding && Student::query()->whereKey($student->id)->value('status') === Student::STATUS_SUSPENDED) {
                throw new DomainException('Suspended students cannot board the van until their dues are paid.');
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

            // Otherwise a correction would let the trip close around an open safety case.
            if ($takenOffVan) {
                $openCase = Alert::query()
                    ->whereIn('type', [Alert::TYPE_PIN_LOCK, Alert::TYPE_UNATTENDED_DROP])
                    ->where('status', '!=', Alert::STATUS_RESOLVED)
                    ->whereHas('boardingEvent', fn ($q) => $q->where('student_id', $student->id))
                    ->exists();

                if ($openCase || $this->lockGuardiansOf($student)->contains->pin_locked) {
                    throw new DomainException("{$student->name} has a locked handover or an open safety alert. Settle that first; the child stays marked as boarded.");
                }

                if ($reason === '') {
                    throw ValidationException::withMessages(['reason' => "Enter why {$student->name} is being taken off the van."]);
                }

                $event->caseNotes()->create([
                    'user_id' => $actor->id,
                    'note' => 'Boarded to '.BoardingEvent::BOARDING_MARKS[$status].": {$reason}",
                ]);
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
