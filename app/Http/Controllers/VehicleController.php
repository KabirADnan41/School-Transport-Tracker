<?php

namespace App\Http\Controllers;

use App\Models\Route;
use App\Models\Vehicle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class VehicleController extends Controller
{
    /**
     * Display a listing of provider vehicles.
     */
    public function index(Request $request): View
    {
        $providerId = $request->user()->provider_id;

        $vehicles = Vehicle::query()
            ->where('provider_id', $providerId)
            ->withCount(['trips', 'staffAssignments'])
            ->with(['staffAssignments.route', 'staffAssignments.driver'])
            ->orderBy('registration_number')
            ->get();

        $stats = [
            'total' => $vehicles->count(),
            'active' => $vehicles->where('status', Vehicle::STATUS_ACTIVE)->count(),
            'valid' => $vehicles->filter(fn (Vehicle $v) => $v->isFitnessValid())->count(),
            'expired' => $vehicles->filter(fn (Vehicle $v) => $v->isExpired())->count(),
            'expiring_soon' => $vehicles->filter(fn (Vehicle $v) => $v->isExpiringSoon())->count(),
        ];

        return view('vehicles.index', compact('vehicles', 'stats'));
    }

    /**
     * Show the form for creating a new vehicle.
     */
    public function create(): View
    {
        return view('vehicles.create');
    }

    /**
     * Store a newly created vehicle.
     */
    public function store(Request $request): RedirectResponse
    {
        $providerId = $request->user()->provider_id;

        $validated = $request->validate([
            'registration_number' => [
                'required',
                'string',
                'max:50',
                Rule::unique('vehicles', 'registration_number'),
            ],
            'capacity' => ['required', 'integer', 'min:1', 'max:150'],
            'fitness_expiry_date' => ['required', 'date_format:Y-m-d'],
            'status' => ['required', Rule::in([Vehicle::STATUS_ACTIVE, Vehicle::STATUS_MAINTENANCE, Vehicle::STATUS_RETIRED])],
        ]);

        $vehicle = Vehicle::create([
            'provider_id' => $providerId,
            'registration_number' => strtoupper(trim($validated['registration_number'])),
            'capacity' => $validated['capacity'],
            'fitness_expiry_date' => $validated['fitness_expiry_date'],
            'status' => $validated['status'],
        ]);

        $message = "Vehicle '{$vehicle->registration_number}' added to fleet.";
        if ($vehicle->isExpired()) {
            $message .= " Note: Fitness certificate is expired; this vehicle cannot be assigned to routes until renewed.";
        }

        return redirect()
            ->route('vehicles.index')
            ->with('status', $message);
    }

    /**
     * Display the specified vehicle with assignment and trip history.
     */
    public function show(Request $request, Vehicle $vehicle): View
    {
        $this->authorizeProvider($request, $vehicle->provider_id);

        $vehicle->load([
            'staffAssignments.route',
            'staffAssignments.driver',
            'staffAssignments.attendant',
            'trips' => fn ($q) => $q->latest('trip_date')->limit(10),
        ]);

        return view('vehicles.show', compact('vehicle'));
    }

    /**
     * Show the form for editing the specified vehicle.
     */
    public function edit(Request $request, Vehicle $vehicle): View
    {
        $this->authorizeProvider($request, $vehicle->provider_id);

        return view('vehicles.edit', compact('vehicle'));
    }

    /**
     * Update the specified vehicle details.
     */
    public function update(Request $request, Vehicle $vehicle): RedirectResponse
    {
        $this->authorizeProvider($request, $vehicle->provider_id);

        $validated = $request->validate([
            'registration_number' => [
                'required',
                'string',
                'max:50',
                Rule::unique('vehicles', 'registration_number')->ignore($vehicle->id),
            ],
            'capacity' => ['required', 'integer', 'min:1', 'max:150'],
            'fitness_expiry_date' => ['required', 'date_format:Y-m-d'],
            'status' => ['required', Rule::in([Vehicle::STATUS_ACTIVE, Vehicle::STATUS_MAINTENANCE, Vehicle::STATUS_RETIRED])],
        ]);

        $error = DB::transaction(function () use ($vehicle, $validated) {
            $current = Vehicle::query()->lockForUpdate()->findOrFail($vehicle->id);

            // Only shrinking can strand a rider.
            if ($validated['capacity'] < $current->capacity) {
                $routeIds = $current->staffAssignments()->active()->lockForUpdate()->pluck('route_id')->unique();
                Route::query()->whereKey($routeIds)->orderBy('id')->lockForUpdate()->get();

                foreach ($routeIds as $routeId) {
                    if ($error = Route::seatError($routeId, capacity: (int) $validated['capacity'])) {
                        return $error;
                    }
                }
            }

            $vehicle->update([
                'registration_number' => strtoupper(trim($validated['registration_number'])),
                'capacity' => $validated['capacity'],
                'fitness_expiry_date' => $validated['fitness_expiry_date'],
                'status' => $validated['status'],
            ]);

            return null;
        });

        if ($error !== null) {
            return back()->withErrors(['capacity' => $error])->withInput();
        }

        $message = "Vehicle '{$vehicle->registration_number}' updated successfully.";
        if ($vehicle->isExpired()) {
            $message .= " Warning: Fitness certificate is expired; this vehicle cannot be assigned to any route.";
        }

        return redirect()
            ->route('vehicles.index')
            ->with('status', $message);
    }

    /**
     * Remove the specified vehicle from the fleet.
     */
    public function destroy(Request $request, Vehicle $vehicle): RedirectResponse
    {
        $this->authorizeProvider($request, $vehicle->provider_id);

        if ($vehicle->trips()->exists()) {
            return back()->withErrors([
                'vehicle' => "Cannot delete vehicle '{$vehicle->registration_number}': historical trips exist. Set its status to 'Retired' instead.",
            ]);
        }

        if ($vehicle->staffAssignments()->exists()) {
            return back()->withErrors([
                'vehicle' => "Cannot delete vehicle '{$vehicle->registration_number}': it is linked to staff assignments. Remove those assignments first.",
            ]);
        }

        $reg = $vehicle->registration_number;
        $vehicle->delete();

        return redirect()
            ->route('vehicles.index')
            ->with('status', "Vehicle '{$reg}' was removed from the fleet.");
    }

    /**
     * Ensure the authenticated user's provider matches the resource's provider.
     */
    private function authorizeProvider(Request $request, int $resourceProviderId): void
    {
        abort_unless($request->user()->provider_id === $resourceProviderId, 404);
    }
}
