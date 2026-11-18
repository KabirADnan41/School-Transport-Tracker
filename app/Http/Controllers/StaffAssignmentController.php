<?php

namespace App\Http\Controllers;

use App\Models\Route;
use App\Models\StaffAssignment;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Which driver, attendant and bus run a route in a shift. Trip generation builds each day's trips from these. */
class StaffAssignmentController extends Controller
{
    public function create(Request $request): View
    {
        return view('staff.assign', $this->formData($request, new StaffAssignment(['is_active' => true])));
    }

    public function store(Request $request): RedirectResponse
    {
        $assignment = new StaffAssignment($this->validated($request));

        if ($error = $this->conflict($assignment)) {
            return back()->withErrors(['assignment' => $error])->withInput();
        }

        $assignment->save();

        return redirect()->route('staff.index')->with('status', 'Crew assigned.');
    }

    public function edit(Request $request, StaffAssignment $assignment): View
    {
        $this->authorizeAssignment($request, $assignment);

        return view('staff.assign', $this->formData($request, $assignment));
    }

    public function update(Request $request, StaffAssignment $assignment): RedirectResponse
    {
        $this->authorizeAssignment($request, $assignment);

        $assignment->fill($this->validated($request));

        if ($error = $this->conflict($assignment)) {
            return back()->withErrors(['assignment' => $error])->withInput();
        }

        $assignment->save();

        return redirect()->route('staff.index')->with('status', 'Assignment updated.');
    }

    public function destroy(Request $request, StaffAssignment $assignment): RedirectResponse
    {
        $this->authorizeAssignment($request, $assignment);
        $assignment->delete();

        return redirect()->route('staff.index')->with('status', 'Assignment removed. Existing trips are not affected.');
    }

    private function conflict(StaffAssignment $assignment): ?string
    {
        if (! $assignment->is_active) {
            return null;
        }

        $routeTaken = StaffAssignment::query()
            ->active()
            ->where('route_id', $assignment->route_id)
            ->where('shift', $assignment->shift)
            ->when($assignment->exists, fn ($q) => $q->whereKeyNot($assignment->getKey()))
            ->exists();

        if ($routeTaken) {
            return 'That route already has an active crew for this shift. Edit or deactivate it first.';
        }

        if (! $assignment->vehicle()->first()?->canBeAssigned()) {
            return 'That vehicle cannot be assigned: it is not active or its fitness certificate has expired.';
        }

        return $assignment->hasShiftConflict()
            ? 'The driver, attendant or bus is already on another route in this shift.'
            : null;
    }

    private function validated(Request $request): array
    {
        $providerId = $request->user()->provider_id;
        $ownedBy = fn (string $table, ?string $role = null) => Rule::exists($table, 'id')
            ->where('provider_id', $providerId)
            ->when($role, fn ($rule) => $rule->where('role', $role)->where('is_active', true));

        $data = $request->validate([
            'route_id' => ['required', 'integer', $ownedBy('routes')],
            'vehicle_id' => ['required', 'integer', $ownedBy('vehicles')],
            'driver_id' => ['required', 'integer', $ownedBy('users', User::ROLE_DRIVER)],
            'attendant_id' => ['nullable', 'integer', $ownedBy('users', User::ROLE_ATTENDANT)],
            'shift' => ['required', Rule::in(config('transport.shifts'))],
        ]);

        return $data + ['is_active' => $request->boolean('is_active')];
    }

    private function formData(Request $request, StaffAssignment $assignment): array
    {
        $providerId = $request->user()->provider_id;
        $staff = User::query()->where('provider_id', $providerId)->where('is_active', true)->orderBy('name');

        return [
            'assignment' => $assignment,
            'routes' => Route::query()->where('provider_id', $providerId)->orderBy('name')->get(),
            'vehicles' => Vehicle::query()->where('provider_id', $providerId)->orderBy('registration_number')->get(),
            'drivers' => (clone $staff)->where('role', User::ROLE_DRIVER)->get(),
            'attendants' => (clone $staff)->where('role', User::ROLE_ATTENDANT)->get(),
            'shifts' => config('transport.shifts'),
        ];
    }

    private function authorizeAssignment(Request $request, StaffAssignment $assignment): void
    {
        abort_unless($assignment->route()->where('provider_id', $request->user()->provider_id)->exists(), 404);
    }
}
