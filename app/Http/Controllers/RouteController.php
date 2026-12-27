<?php

namespace App\Http\Controllers;

use App\Models\Route;
use App\Models\RouteStop;
use App\Models\Stop;
use App\Models\Student;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RouteController extends Controller
{
    /**
     * Display a listing of routes and defined stops.
     */
    public function index(Request $request): View
    {
        $providerId = $request->user()->provider_id;

        $routes = Route::query()
            ->where('provider_id', $providerId)
            ->withCount(['routeStops', 'students'])
            ->with(['routeStops.stop'])
            ->orderBy('name')
            ->get();

        $stops = Stop::query()
            ->where('provider_id', $providerId)
            ->withCount(['routeStops', 'students'])
            ->orderBy('name')
            ->get();

        return view('routes.index', compact('routes', 'stops'));
    }

    /**
     * Show the form for creating a new route.
     */
    public function create(): View
    {
        return view('routes.create');
    }

    /**
     * Store a newly created route.
     */
    public function store(Request $request): RedirectResponse
    {
        $providerId = $request->user()->provider_id;

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('routes')->where('provider_id', $providerId),
            ],
            'monthly_fee' => ['required', 'numeric', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $route = Route::create([
            'provider_id' => $providerId,
            'name' => $validated['name'],
            'monthly_fee' => $validated['monthly_fee'],
            'is_active' => $request->boolean('is_active', true),
        ]);

        return redirect()
            ->route('routes.edit', $route)
            ->with('status', "Route '{$route->name}' created successfully. Now configure its stops.");
    }

    /**
     * Display the specified route (redirects to edit view).
     */
    public function show(Route $route): RedirectResponse
    {
        return redirect()->route('routes.edit', $route);
    }

    /**
     * Show the form for editing the route and configuring its ordered stops.
     */
    public function edit(Request $request, Route $route): View
    {
        $this->authorizeProvider($request, $route->provider_id);

        $route->load(['routeStops.stop']);

        $assignedStopIds = $route->routeStops->pluck('stop_id')->all();

        $availableStops = Stop::query()
            ->where('provider_id', $request->user()->provider_id)
            ->whereNotIn('id', $assignedStopIds)
            ->orderBy('name')
            ->get();

        $allStops = Stop::query()
            ->where('provider_id', $request->user()->provider_id)
            ->orderBy('name')
            ->get();

        return view('routes.edit', compact('route', 'availableStops', 'allStops'));
    }

    /**
     * Update the specified route details.
     */
    public function update(Request $request, Route $route): RedirectResponse
    {
        $this->authorizeProvider($request, $route->provider_id);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('routes')
                    ->where('provider_id', $route->provider_id)
                    ->ignore($route->id),
            ],
            'monthly_fee' => ['required', 'numeric', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $route->update([
            'name' => $validated['name'],
            'monthly_fee' => $validated['monthly_fee'],
            'is_active' => $request->boolean('is_active'),
        ]);

        return redirect()
            ->route('routes.edit', $route)
            ->with('status', 'Route details updated successfully.');
    }

    /**
     * Remove the specified route.
     */
    public function destroy(Request $request, Route $route): RedirectResponse
    {
        $this->authorizeProvider($request, $route->provider_id);

        if ($route->students()->exists()) {
            return back()->withErrors(['route' => "Cannot delete route '{$route->name}': students are currently enrolled on it."]);
        }

        if ($route->trips()->exists()) {
            return back()->withErrors(['route' => "Cannot delete route '{$route->name}': historical trips exist. Consider marking it inactive instead."]);
        }

        DB::transaction(function () use ($route) {
            $route->routeStops()->delete();
            $route->delete();
        });

        return redirect()
            ->route('routes.index')
            ->with('status', "Route '{$route->name}' was deleted successfully.");
    }

    /**
     * Add a stop to the route with scheduled times.
     */
    public function addStop(Request $request, Route $route): RedirectResponse
    {
        $this->authorizeProvider($request, $route->provider_id);

        $validated = $request->validate([
            'stop_id' => [
                'required',
                Rule::exists('stops', 'id')->where('provider_id', $route->provider_id),
            ],
            'morning_scheduled_time' => ['nullable', 'date_format:H:i'],
            'afternoon_scheduled_time' => ['nullable', 'date_format:H:i'],
        ]);

        if ($route->routeStops()->where('stop_id', $validated['stop_id'])->exists()) {
            return back()->withErrors(['stop_id' => 'This stop is already part of the route.']);
        }

        $nextOrder = $route->nextStopOrder();

        $route->routeStops()->create([
            'stop_id' => $validated['stop_id'],
            'stop_order' => $nextOrder,
            'morning_scheduled_time' => $validated['morning_scheduled_time'] ? "{$validated['morning_scheduled_time']}:00" : null,
            'afternoon_scheduled_time' => $validated['afternoon_scheduled_time'] ? "{$validated['afternoon_scheduled_time']}:00" : null,
        ]);

        return redirect()
            ->route('routes.edit', $route)
            ->with('status', 'Stop added to route successfully.');
    }

    /**
     * Update scheduled times for an existing route stop.
     */
    public function updateStop(Request $request, Route $route, RouteStop $routeStop): RedirectResponse
    {
        $this->authorizeProvider($request, $route->provider_id);
        abort_unless($routeStop->route_id === $route->id, 404);

        $validated = $request->validate([
            'morning_scheduled_time' => ['nullable', 'date_format:H:i'],
            'afternoon_scheduled_time' => ['nullable', 'date_format:H:i'],
        ]);

        $routeStop->update([
            'morning_scheduled_time' => $validated['morning_scheduled_time'] ? "{$validated['morning_scheduled_time']}:00" : null,
            'afternoon_scheduled_time' => $validated['afternoon_scheduled_time'] ? "{$validated['afternoon_scheduled_time']}:00" : null,
        ]);

        return redirect()
            ->route('routes.edit', $route)
            ->with('status', 'Scheduled times updated.');
    }

    /**
     * Remove a stop from the route and re-order remaining stops contiguously.
     */
    public function removeStop(Request $request, Route $route, RouteStop $routeStop): RedirectResponse
    {
        $this->authorizeProvider($request, $route->provider_id);
        abort_unless($routeStop->route_id === $route->id, 404);

        $removed = DB::transaction(function () use ($route, $routeStop) {
            // SRS F1: a stop with students assigned cannot be deleted.
            if (Student::query()->where('route_id', $route->id)->where('stop_id', $routeStop->stop_id)->lockForUpdate()->exists()) {
                return false;
            }

            $routeStop->delete();

            // Re-sequence all stops after the deleted one
            $remaining = $route->routeStops()->orderBy('stop_order')->get();
            foreach ($remaining as $index => $item) {
                $newOrder = $index + 1;
                if ($item->stop_order !== $newOrder) {
                    $item->update(['stop_order' => $newOrder]);
                }
            }

            return true;
        });

        if (! $removed) {
            return redirect()
                ->route('routes.edit', $route)
                ->withErrors(['stop' => 'Stop not removed: students of this route are assigned to it. Move them to another stop first.']);
        }

        return redirect()
            ->route('routes.edit', $route)
            ->with('status', 'Stop removed from route.');
    }

    /**
     * Move a stop up or down in the route order.
     */
    public function moveStop(Request $request, Route $route, RouteStop $routeStop, string $direction): RedirectResponse
    {
        $this->authorizeProvider($request, $route->provider_id);
        abort_unless($routeStop->route_id === $route->id, 404);

        if (! in_array($direction, ['up', 'down'], true)) {
            return back()->withErrors(['direction' => 'Invalid direction specified.']);
        }

        $currentOrder = $routeStop->stop_order;
        $targetOrder = $direction === 'up' ? $currentOrder - 1 : $currentOrder + 1;

        if ($targetOrder < 1) {
            return back()->withErrors(['order' => 'Stop is already first in order.']);
        }

        $adjacentStop = $route->routeStops()->where('stop_order', $targetOrder)->first();

        if (! $adjacentStop) {
            return back()->withErrors(['order' => 'Stop is already last in order.']);
        }

        DB::transaction(function () use ($routeStop, $adjacentStop, $currentOrder, $targetOrder) {
            // Use temporary 0 to avoid violating the unique(['route_id', 'stop_order']) constraint
            $routeStop->update(['stop_order' => 0]);
            $adjacentStop->update(['stop_order' => $currentOrder]);
            $routeStop->update(['stop_order' => $targetOrder]);
        });

        return redirect()
            ->route('routes.edit', $route)
            ->with('status', "Stop moved {$direction} successfully.");
    }

    /**
     * Store a newly created standalone stop.
     */
    public function storeStop(Request $request): RedirectResponse
    {
        $providerId = $request->user()->provider_id;

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('stops')->where('provider_id', $providerId),
            ],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $stop = Stop::create([
            'provider_id' => $providerId,
            'name' => $validated['name'],
            'latitude' => $validated['latitude'],
            'longitude' => $validated['longitude'],
        ]);

        return back()->with('status', "Stop '{$stop->name}' created successfully.");
    }

    /**
     * Delete a stop, strictly enforcing the rule:
     * "a stop with students assigned cannot be deleted".
     */
    public function destroyStop(Request $request, Stop $stop): RedirectResponse
    {
        $this->authorizeProvider($request, $stop->provider_id);

        if ($stop->hasAssignedStudents()) {
            return back()->withErrors([
                'stop' => "Cannot delete stop '{$stop->name}': {$stop->students()->count()} student(s) are currently assigned to this stop.",
            ]);
        }

        if ($stop->routeStops()->exists()) {
            return back()->withErrors([
                'stop' => "Cannot delete stop '{$stop->name}': it is currently included in {$stop->routeStops()->count()} route(s). Remove it from those routes first.",
            ]);
        }

        if ($stop->tripStops()->exists()) {
            return back()->withErrors([
                'stop' => "Cannot delete stop '{$stop->name}': past trips stopped there.",
            ]);
        }

        $stop->delete();

        return back()->with('status', "Stop '{$stop->name}' was deleted successfully.");
    }

    /**
     * Ensure the authenticated user's provider matches the resource's provider.
     */
    private function authorizeProvider(Request $request, int $resourceProviderId): void
    {
        abort_unless($request->user()->provider_id === $resourceProviderId, 404);
    }
}
