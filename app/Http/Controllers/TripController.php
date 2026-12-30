<?php

namespace App\Http\Controllers;

use App\Models\Alert;
use App\Models\AuthorizedPickup;
use App\Models\BoardingEvent;
use App\Models\Student;
use App\Models\Trip;
use App\Models\User;
use App\Services\ReconciliationService;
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

        // Guardians get delay alerts only: safety alerts name other families' children.
        $alerts = $trip->alerts()
            ->when($user->hasRole(User::ROLE_GUARDIAN), fn ($q) => $q->whereIn('type', Alert::DELAY_TYPES))
            ->with('tripStop.stop')->latest()->get();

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
            'canSetTimes' => $user->hasRole(User::ROLE_ADMIN, User::ROLE_DISPATCHER),
            // Null unless dispatch has to replace a missing attendant.
            'replacements' => $user->hasRole(User::ROLE_DISPATCHER)
                && in_array($trip->status, [Trip::STATUS_SCHEDULED, Trip::STATUS_IN_PROGRESS], true)
                && ! $trip->hasAttendant()
                    ? User::query()->where('provider_id', $trip->provider_id)->where('role', User::ROLE_ATTENDANT)
                        ->where('is_active', true)->orderBy('name')->get()
                    : null,
        ]);
    }

    public function assignAttendant(Request $request, Trip $trip): RedirectResponse
    {
        abort_unless($trip->provider_id === $request->user()->provider_id, 404);
        $data = $request->validate(['attendant_id' => ['required', 'integer'], 'reason' => ['nullable', 'string', 'max:200']]);

        $attendant = $this->trips->assignReplacementAttendant($trip, (int) $data['attendant_id'], $request->user(), $data['reason'] ?? null);

        return back()->with('status', "{$attendant->name} is now the attendant on this trip. No child's handover has changed.");
    }

    /** SRS F13: the head count, with a per-child drop-off at the destination on morning runs. */
    public function arrival(Request $request, Trip $trip, ReconciliationService $reconciliation): View
    {
        $user = $request->user();
        abort_unless($trip->provider_id === $user->provider_id, 404);
        abort_unless($user->hasRole(User::ROLE_DISPATCHER) || $user->id === $trip->attendant_id, 403);

        $trip->load(['route', 'vehicle']);
        $result = $reconciliation->check($trip);

        return view('attendant.arrival', $result + [
            'trip' => $trip,
            'boardedCount' => $trip->boardingEvents()->where('boarding_status', BoardingEvent::BOARDING_BOARDED)->count(),
            'droppedOff' => $trip->boardingEvents()
                ->where('handover_status', BoardingEvent::HANDOVER_VERIFIED)
                ->whereNotNull('dropped_off_at')
                ->with('student')
                ->orderBy('dropped_off_at')
                ->get(),
            'approvedPickups' => AuthorizedPickup::query()
                ->whereIn('student_id', $result['unaccounted']->pluck('student_id'))
                ->where('approval_status', AuthorizedPickup::STATUS_APPROVED)
                ->orderBy('name')
                ->get()
                ->groupBy('student_id'),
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
