<?php

namespace App\Http\Controllers;

use App\Models\Alert;
use App\Models\Trip;
use App\Models\TripChecklist;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * F7: the driver's pre-trip safety checklist.
 * The trip's driver submits it; dispatch can read it and is alerted when an item fails.
 */
class TripChecklistController extends Controller
{
    private const ALERT_TYPE = 'checklist';

    public function __construct(private NotificationService $notifier) {}

    public function index(Request $request, Trip $trip): View
    {
        $user = $request->user();
        abort_unless($trip->isVisibleTo($user), 404);
        abort_unless($this->isDriverOf($trip, $user) || $user->hasRole(User::ROLE_ADMIN, User::ROLE_DISPATCHER), 403);

        $trip->load(['route', 'vehicle', 'driver', 'checklist']);

        return view('driver.checklist', [
            'trip' => $trip,
            'checklist' => $trip->checklist,
            'canSubmit' => $this->isDriverOf($trip, $user) && $trip->status === Trip::STATUS_SCHEDULED,
        ]);
    }

    public function store(Request $request, Trip $trip): RedirectResponse
    {
        $user = $request->user();
        abort_unless($trip->isVisibleTo($user), 404);
        abort_unless($this->isDriverOf($trip, $user), 403);

        if ($trip->status !== Trip::STATUS_SCHEDULED) {
            return back()->withErrors(['checklist' => 'The checklist can only be submitted before the trip starts.']);
        }

        // Every item needs an explicit answer, so a skipped item is never read as a pass or a fail.
        $items = $request->validate(
            array_fill_keys(array_keys(TripChecklist::ITEMS), ['required', 'boolean']),
            ['required' => 'Mark :attribute as OK or Problem.'],
            array_map('strtolower', TripChecklist::ITEMS),
        );

        $checklist = DB::transaction(function () use ($trip, $user, $items) {
            $checklist = $trip->checklist()->firstOrNew();
            $checklist->fill($items + ['driver_id' => $user->id]);
            $checklist->passed = $checklist->evaluatePass();
            // Always stamped: identical answers sent again are still today's check.
            $checklist->updated_at = $checklist->freshTimestamp();
            $checklist->save();

            if (! $checklist->passed) {
                $this->alertDispatch($trip, $checklist);
            }

            return $checklist;
        });

        return redirect()
            ->route('trips.checklist.index', $trip)
            ->with('status', $checklist->passed
                ? 'Checklist passed.'
                : 'Checklist saved. Dispatch has been alerted about: '.implode(', ', $checklist->failedItems()).'.');
    }

    private function isDriverOf(Trip $trip, User $user): bool
    {
        return $user->hasRole(User::ROLE_DRIVER) && $trip->driver_id === $user->id;
    }

    /**
     * One unresolved checklist alert per trip. Dispatchers are notified when it is
     * raised or when the failed items change, not on an identical resubmission.
     */
    private function alertDispatch(Trip $trip, TripChecklist $checklist): void
    {
        $trip->loadMissing(['route', 'vehicle']);

        $message = "Pre-trip checklist failed for {$trip->route->name} ({$trip->shift}) on "
            ."{$trip->trip_date->format('j M Y')}, vehicle {$trip->vehicle->registration_number}: "
            .implode(', ', $checklist->failedItems()).'.';

        $alert = Alert::query()
            ->where('trip_id', $trip->id)
            ->where('type', self::ALERT_TYPE)
            ->where('status', '!=', Alert::STATUS_RESOLVED)
            ->first();

        if ($alert?->message === $message) {
            return;
        }

        $attributes = [
            'message' => $message,
            'severity' => Alert::SEVERITY_CRITICAL,
            'status' => Alert::STATUS_OPEN,
            'acknowledged_at' => null,
        ];

        $alert
            ? $alert->update($attributes)
            : Alert::create($attributes + [
                'provider_id' => $trip->provider_id,
                'trip_id' => $trip->id,
                'type' => self::ALERT_TYPE,
            ]);

        $this->notifier->send(
            $this->notifier->dispatchersOf($trip->provider_id),
            'checklist_failed',
            "Safety check failed: {$trip->route->name}",
            $message,
        );
    }
}
