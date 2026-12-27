<?php

namespace App\Http\Controllers;

use App\Models\AbsenceRequest;
use App\Models\BoardingEvent;
use App\Models\Student;
use App\Models\Trip;
use App\Models\TripStop;
use App\Models\User;
use App\Services\HandoverService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * SRS F11: Boarding attendance.
 *
 * At each stop the trip's attendant marks each child as boarded, absent or no-show.
 * The dispatcher follows along and can only undo a wrong "boarded" mark, except on a
 * trip with no working attendant, where the dispatcher does the marking.
 */
class BoardingController extends Controller
{
    public function __construct(private HandoverService $handovers) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_if($user->provider_id === null, 403);

        $tripId = $request->integer('trip') ?: null;
        abort_if($tripId && ! Trip::query()->visibleTo($user)->whereKey($tripId)->exists(), 404);

        $trips = Trip::query()
            ->visibleTo($user)
            ->where('status', Trip::STATUS_IN_PROGRESS)
            ->when($tripId, fn ($q) => $q->whereKey($tripId))
            ->with(['route', 'tripStops.stop', 'boardingEvents'])
            ->orderBy('route_id')
            ->get();

        $students = Student::query()
            ->with('stop')
            ->where('provider_id', $user->provider_id)
            ->where(fn ($q) => $q->whereIn('route_id', $trips->pluck('route_id'))
                ->orWhereIn('id', $trips->flatMap->boardingEvents->pluck('student_id')))
            ->orderBy('name')
            ->get();

        $rosters = [];
        foreach ($trips as $trip) {
            $events = $trip->boardingEvents->keyBy('student_id');

            // Riders: active and suspended children (suspended ones are flagged so nobody boards
            // them by mistake), plus anyone already marked on this trip, even if moved since.
            $riders = $students->filter(fn (Student $s) => $events->has($s->id)
                || ((int) $s->route_id === (int) $trip->route_id && $s->status !== Student::STATUS_INACTIVE));
            $stopOf = fn (Student $s) => $events->get($s->id)?->stop_id ?? $s->stop_id;

            $rosters[$trip->id] = [
                'events' => $events,
                'mayMark' => $user->hasRole(User::ROLE_ATTENDANT) || ! $trip->hasAttendant(),
                'byStop' => $riders->groupBy($stopOf),
                'elsewhere' => $riders->reject(fn (Student $s) => $trip->tripStops->contains('stop_id', $stopOf($s))),
                // Planned absences (F12) are only a hint: the attendant records what actually happened.
                'planned' => AbsenceRequest::query()
                    ->effectiveOn($trip->trip_date)
                    ->whereIn('student_id', $riders->pluck('id'))
                    ->pluck('student_id')
                    ->flip(),
            ];
        }

        return view('attendant.stop', [
            'trips' => $trips,
            'rosters' => $rosters,
            'canMark' => $user->hasRole(User::ROLE_ATTENDANT),
            'tripFilterId' => $tripId,
        ]);
    }

    public function store(Request $request, TripStop $tripStop, Student $student): RedirectResponse
    {
        $user = $request->user();
        $trip = $tripStop->trip;

        abort_unless((int) $trip->provider_id === (int) $user->provider_id
            && (int) $student->provider_id === (int) $user->provider_id, 404);
        $isDispatcher = $user->hasRole(User::ROLE_DISPATCHER);
        abort_unless($isDispatcher || (int) $trip->attendant_id === (int) $user->id, 403);

        // A child already on the trip stays at that stop of it, even if moved since. One whose
        // stop is not on the trip (or who has none) is marked through any of its stops.
        $event = $trip->boardingEvents()->where('student_id', $student->id)->first();
        $stopId = $event?->stop_id ?? $student->stop_id;
        abort_unless(($event || (int) $student->route_id === (int) $trip->route_id)
            && ((int) $stopId === (int) $tripStop->stop_id || ! $trip->tripStops()->where('stop_id', $stopId)->exists()), 404);

        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(BoardingEvent::BOARDING_MARKS))],
            'reason' => ['nullable', 'string', 'max:450'],
        ]);

        $boarding = $data['status'] === BoardingEvent::BOARDING_BOARDED;
        abort_if($isDispatcher && $boarding && $trip->hasAttendant(), 403);

        try {
            $this->handovers->markAttendance($trip, $student, $user, $data['status'], $data['reason'] ?? null);
        } catch (DomainException $e) {
            return back()->withErrors(['boarding' => $e->getMessage()]);
        }

        return back()->with('status', "{$student->name}: ".BoardingEvent::BOARDING_MARKS[$data['status']].'.'
            .($boarding ? $student->notRidingWarning() : ''));
    }
}
