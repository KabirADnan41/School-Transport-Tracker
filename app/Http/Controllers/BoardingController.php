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
 * The dispatcher can follow along but cannot mark.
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
            ->where('provider_id', $user->provider_id)
            ->whereIn('route_id', $trips->pluck('route_id'))
            ->orderBy('name')
            ->get();

        $rosters = [];
        foreach ($trips as $trip) {
            $events = $trip->boardingEvents->keyBy('student_id');

            // Riders: active and suspended children (suspended ones are flagged so nobody boards
            // them by mistake), plus anyone already marked on this trip.
            $riders = $students->where('route_id', $trip->route_id)->filter(
                fn (Student $s) => $s->status !== Student::STATUS_INACTIVE || $events->has($s->id),
            );

            $rosters[$trip->id] = [
                'events' => $events,
                'byStop' => $riders->groupBy('stop_id'),
                'elsewhere' => $riders->whereNotIn('stop_id', $trip->tripStops->pluck('stop_id')),
                // Planned absences (F12) are only a hint: the attendant records what actually happened.
                'planned' => AbsenceRequest::query()
                    ->whereIn('student_id', $riders->pluck('id'))
                    ->whereIn('status', ['pending', 'approved'])
                    ->whereDate('start_date', '<=', $trip->trip_date->toDateString())
                    ->whereDate('end_date', '>=', $trip->trip_date->toDateString())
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
        abort_unless((int) $trip->attendant_id === (int) $user->id, 403);
        abort_unless((int) $student->route_id === (int) $trip->route_id
            && (int) $student->stop_id === (int) $tripStop->stop_id, 404);

        $data = $request->validate(['status' => ['required', Rule::in(array_keys(BoardingEvent::BOARDING_MARKS))]]);

        try {
            $this->handovers->markAttendance($trip, $student, $user, $data['status']);
        } catch (DomainException $e) {
            return back()->withErrors(['boarding' => $e->getMessage()]);
        }

        return back()->with('status', "{$student->name}: ".BoardingEvent::BOARDING_MARKS[$data['status']].'.');
    }
}
