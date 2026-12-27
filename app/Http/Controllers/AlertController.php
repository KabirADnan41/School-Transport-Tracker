<?php

namespace App\Http\Controllers;

use App\Models\Alert;
use App\Models\User;
use App\Services\TripService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AlertController extends Controller
{
    private const FILTERS = ['active', 'resolved', 'all'];

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user->hasRole(User::ROLE_ADMIN, User::ROLE_DISPATCHER), 403);

        $filter = in_array($request->query('status'), self::FILTERS, true) ? $request->query('status') : 'active';

        $alerts = Alert::query()
            ->where('provider_id', $user->provider_id)
            ->when($filter === 'active', fn ($q) => $q->where('status', '!=', Alert::STATUS_RESOLVED))
            ->when($filter === 'resolved', fn ($q) => $q->where('status', Alert::STATUS_RESOLVED))
            ->with(['trip.route', 'tripStop.stop', 'boardingEvent'])
            ->orderByRaw("case severity when 'critical' then 0 when 'major' then 1 else 2 end")
            ->latest('updated_at')
            ->paginate(20)
            ->withQueryString();

        return view('dispatcher.alerts', ['alerts' => $alerts, 'filter' => $filter, 'filters' => self::FILTERS]);
    }

    public function acknowledge(Request $request, Alert $alert): RedirectResponse
    {
        $this->authorizeAlert($request, $alert);
        $alert->acknowledge();

        return back()->with('status', 'Alert acknowledged.');
    }

    public function resolve(Request $request, Alert $alert): RedirectResponse
    {
        $this->authorizeAlert($request, $alert);

        // Closing this by hand would look like the child had been handed over.
        if ($alert->type === Alert::TYPE_UNATTENDED_DROP && $alert->boardingEvent?->isUnattendedOpen()) {
            return back()->withErrors(['alert' => 'The child has not been handed over yet. This alert closes when the handover is recorded.']);
        }

        $alert->resolve();

        return back()->with('status', 'Alert resolved.');
    }

    public function checkDelays(TripService $trips): RedirectResponse
    {
        $count = $trips->detectOverdueStops();

        return back()->with('status', $count > 0
            ? "{$count} new or escalated delay alert(s)."
            : 'No new delays found. Every running bus is on schedule or already flagged.');
    }

    private function authorizeAlert(Request $request, Alert $alert): void
    {
        abort_unless($alert->provider_id === $request->user()->provider_id, 404);
    }
}
