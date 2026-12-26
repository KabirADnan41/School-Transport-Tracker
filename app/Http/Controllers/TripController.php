<?php

namespace App\Http\Controllers;

use App\Models\Alert;
use App\Models\Student;
use App\Models\Trip;
use App\Models\User;
use App\Services\TripProgressService;
use App\Services\TripService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TripController extends Controller
{
    public function __construct(private TripService $trips, private TripProgressService $progress) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $date = $this->parseDate($request->query('date'));

        $trips = Trip::query()
            ->visibleTo($user)
            ->whereDate('trip_date', $date->toDateString())
            ->with(['route', 'vehicle', 'driver', 'attendant', 'tripStops'])
            ->withCount(['alerts as open_alerts_count' => fn ($q) => $q->where('status', '!=', Alert::STATUS_RESOLVED)])
            ->orderByRaw("case when shift = 'morning' then 0 else 1 end")
            ->orderBy('route_id')
            ->get();

        return view('trips.index', [
            'trips' => $trips,
            'date' => $date,
            'canGenerate' => $user->hasRole(User::ROLE_ADMIN, User::ROLE_DISPATCHER),
        ]);
    }

    public function show(Request $request, Trip $trip): View
    {
        $user = $request->user();
        abort_unless($trip->isVisibleTo($user), 404);

        $trip->load(['route', 'vehicle', 'driver', 'attendant', 'checklist', 'tripStops.stop']);
        $trip->tripStops->each->setRelation('trip', $trip);

        $alerts = $trip->alerts()->with('tripStop.stop')->latest()->get();

        // The roster is for staff only; guardians do not see other children.
        // Students suspended for unpaid dues are not on the trip: they are left off the
        // roster and only named in a note so staff know not to board them.
        $riding = $user->hasRole(User::ROLE_GUARDIAN)
            ? collect()
            : Student::query()
                ->where('route_id', $trip->route_id)
                ->whereIn('status', [Student::STATUS_ACTIVE, Student::STATUS_SUSPENDED])
                ->orderBy('name')
                ->get();
        $roster = $riding->where('status', Student::STATUS_ACTIVE)->groupBy('stop_id');
        $suspendedStudents = $riding->where('status', Student::STATUS_SUSPENDED)->values();

        // F9: expected time = scheduled time + current delay.
        $expected = $this->progress->expectedTimes($trip)->map(fn ($time) => $time?->format('g:i A'));

        return view('trips.show', [
            'trip' => $trip,
            'expected' => $expected,
            'alerts' => $alerts,
            'roster' => $roster,
            'suspendedStudents' => $suspendedStudents,
            'canOperate' => $trip->canBeOperatedBy($user),
        ]);
    }

    public function generate(Request $request): RedirectResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        $date = CarbonImmutable::parse($data['date']);

        $result = $this->trips->generateDailyTrips($request->user()->provider_id, $date);
        $created = count($result['created']);

        return redirect()
            ->route('trips.index', ['date' => $date->toDateString()])
            ->with('status', "{$created} trip(s) scheduled for {$date->format('l, j M Y')}.")
            ->with('details', $result['skipped']);
    }

    public function start(Request $request, Trip $trip): RedirectResponse
    {
        abort_unless($trip->canBeOperatedBy($request->user()), 403);

        try {
            $this->trips->startTrip($trip);
        } catch (DomainException $e) {
            return back()->withErrors(['trip' => $e->getMessage()]);
        }

        // The driver's location is only shared from driver mode, so take them there.
        if ($request->user()->id === $trip->driver_id) {
            return redirect()->route('trips.drive', $trip)->with('status', 'Trip started. Keep this page open to share your location.');
        }

        return back()->with('status', 'Trip started.');
    }

    public function complete(Request $request, Trip $trip): RedirectResponse
    {
        abort_unless($trip->canBeOperatedBy($request->user()), 403);

        try {
            $this->trips->completeTrip($trip);
        } catch (DomainException $e) {
            return back()->withErrors(['trip' => $e->getMessage()]);
        }

        return back()->with('status', 'Trip completed.');
    }

    private function parseDate(?string $value): CarbonImmutable
    {
        if ($value && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value)) {
            return CarbonImmutable::parse($value);
        }

        return CarbonImmutable::today();
    }
}
