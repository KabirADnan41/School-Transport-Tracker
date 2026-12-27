<?php

namespace App\Services;

use App\Models\Guardian;
use App\Models\Route;
use App\Models\RouteChangeRequest;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * SRS F19: a guardian asks for a new route or stop from a future date, the dispatcher
 * decides, and the daily command moves the student when the date arrives.
 *
 * Lock order is always request, route, student. The locks come before any plain read,
 * so that under MySQL's REPEATABLE READ the seat counts are taken after the route lock.
 */
class RouteChangeService
{
    public function __construct(private NotificationService $notifier) {}

    /**
     * @param  int  $studentId  must be one of the guardian's children
     *
     * @throws DomainException when the child already has an open request
     */
    public function submit(Guardian $guardian, int $studentId, int $routeId, int $stopId, string $effectiveDate): RouteChangeRequest
    {
        return DB::transaction(function () use ($guardian, $studentId, $routeId, $stopId, $effectiveDate) {
            // Two guardians can share a child: the student lock makes their submissions take turns.
            $student = Student::query()->lockForUpdate()->findOrFail($studentId);

            if (RouteChangeRequest::query()->where('student_id', $student->id)->open()->exists()) {
                throw new DomainException("{$student->name} already has a request that is waiting.");
            }

            return RouteChangeRequest::create([
                'student_id' => $student->id,
                'guardian_id' => $guardian->id,
                'requested_route_id' => $routeId,
                'requested_stop_id' => $stopId,
                'effective_date' => $effectiveDate,
                'status' => RouteChangeRequest::STATUS_PENDING,
            ]);
        });
    }

    /** Approve only: the student moves when the effective date arrives, never here. */
    public function approve(RouteChangeRequest $change, User $dispatcher): RouteChangeRequest
    {
        return DB::transaction(function () use ($change, $dispatcher) {
            [$change, $route, $student] = $this->lock($change);

            if ($change->status !== RouteChangeRequest::STATUS_PENDING) {
                throw new DomainException('This request has already been decided.');
            }

            // Guardians are told the child moves on this date, so it must still be ahead.
            if ($change->effective_date->toDateString() <= today()->toDateString()) {
                throw new DomainException('The effective date has passed. Reject this request and ask the guardian to send a new one.');
            }

            if ($problem = $this->problem($change, $route, $student)) {
                throw new DomainException($problem);
            }

            if ($student->route_id !== $route->id && ($capacity = $route->seatCapacity()) !== null
                && $route->seatsTaken() + $route->seatsReserved() >= $capacity) {
                throw new DomainException("{$route->name} is full ({$capacity} seats, counting approved changes not yet applied).");
            }

            $this->decide($change, $dispatcher, RouteChangeRequest::STATUS_APPROVED);
            $this->notifyGuardians($student, 'Route change approved',
                "{$student->name} moves to {$route->name}, stop {$change->stop->name}, from {$change->effective_date->format('j M Y')}.");

            return $change;
        });
    }

    /** Also cancels an approved change that has not been applied, which frees its seat. */
    public function reject(RouteChangeRequest $change, User $dispatcher): RouteChangeRequest
    {
        return DB::transaction(function () use ($change, $dispatcher) {
            [$change, $route, $student] = $this->lock($change);

            if (! $change->isOpen()) {
                throw new DomainException('This request has already been closed.');
            }

            $this->decide($change, $dispatcher, RouteChangeRequest::STATUS_REJECTED);
            $this->notifyGuardians($student, 'Route change rejected',
                "The request to move {$student->name} to {$route->name} from {$change->effective_date->format('j M Y')} was rejected.");

            return $change;
        });
    }

    /**
     * Move every student whose approved change is due. Safe to run again: applied requests are
     * skipped, and a blocked one is retried but only announced when its reason changes.
     * Only the student's route and stop change; trips and boarding records are history.
     *
     * @return array{applied: int, blocked: int}
     */
    public function applyDue(int $providerId, CarbonInterface $today): array
    {
        $due = RouteChangeRequest::query()
            ->where('status', RouteChangeRequest::STATUS_APPROVED)
            ->whereNull('applied_at')
            ->whereDate('effective_date', '<=', $today->toDateString())
            ->whereHas('student', fn ($q) => $q->where('provider_id', $providerId))
            ->orderBy('effective_date')
            ->orderBy('id')
            ->get();

        $result = ['applied' => 0, 'blocked' => 0];

        foreach ($due as $change) {
            // One failing change must not stop the rest of the daily run.
            try {
                if ($outcome = DB::transaction(fn () => $this->apply($change))) {
                    $result[$outcome]++;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $result;
    }

    /** @return 'applied'|'blocked'|null null when someone closed the request in the meantime */
    private function apply(RouteChangeRequest $change): ?string
    {
        [$change, $route, $student] = $this->lock($change);

        if ($change->status !== RouteChangeRequest::STATUS_APPROVED || $change->applied_at !== null) {
            return null;
        }

        $problem = $this->problem($change, $route, $student);

        // Only real riders count now; counting other reservations could leave two changes blocking each other.
        if (! $problem && $student->route_id !== $route->id && ! $route->hasAvailableSeats()) {
            $problem = "{$route->name} is full ({$route->seatCapacity()} seats).";
        }

        if (! $problem) {
            $student->update(['route_id' => $route->id, 'stop_id' => $change->requested_stop_id]);
            $change->update(['applied_at' => now(), 'blocked_reason' => null]);

            return 'applied';
        }

        if ($change->blocked_reason !== $problem) {
            $change->update(['blocked_reason' => $problem]);

            $body = "The approved move of {$student->name} to {$route->name} has not been made: {$problem} It will be retried every day.";
            $this->notifier->send($this->notifier->dispatchersOf($student->provider_id), 'route_change', 'Route change blocked', $body);
            $this->notifyGuardians($student, 'Route change delayed', $body);
        }

        return 'blocked';
    }

    /** @return array{0: RouteChangeRequest, 1: Route, 2: Student} */
    private function lock(RouteChangeRequest $change): array
    {
        $change = RouteChangeRequest::query()->lockForUpdate()->findOrFail($change->id);
        $route = Route::query()->lockForUpdate()->findOrFail($change->requested_route_id);
        $student = Student::query()->lockForUpdate()->findOrFail($change->student_id);

        return [$change, $route, $student];
    }

    /** What has changed since the guardian asked that makes the move impossible, apart from seats. */
    private function problem(RouteChangeRequest $change, Route $route, Student $student): ?string
    {
        return match (true) {
            $student->status === Student::STATUS_INACTIVE => "{$student->name} is no longer enrolled.",
            ! $student->guardians()->whereKey($change->guardian_id)->exists() => 'The guardian who asked is no longer linked to this child.',
            $route->provider_id !== $student->provider_id || ! $route->is_active => "{$route->name} is not running.",
            ! $route->routeStops()->where('stop_id', $change->requested_stop_id)->exists() => "The requested stop is no longer on {$route->name}.",
            default => null,
        };
    }

    private function decide(RouteChangeRequest $change, User $dispatcher, string $status): void
    {
        $change->update(['status' => $status, 'decided_by' => $dispatcher->id, 'decided_at' => now(), 'blocked_reason' => null]);
    }

    private function notifyGuardians(Student $student, string $title, string $body): void
    {
        $this->notifier->send($this->notifier->guardianUsersOf([$student]), 'route_change', $title, $body);
    }
}
