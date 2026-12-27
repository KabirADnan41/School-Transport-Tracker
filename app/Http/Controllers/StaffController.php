<?php

namespace App\Http\Controllers;

use App\Models\PinLockClearance;
use App\Models\StaffAssignment;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Staff accounts (drivers, attendants, dispatchers) and, on the same page, who crews which route. */
class StaffController extends Controller
{
    public const STAFF_ROLES = [User::ROLE_DRIVER, User::ROLE_ATTENDANT, User::ROLE_DISPATCHER];

    public function index(Request $request): View
    {
        $providerId = $request->user()->provider_id;

        return view('staff.index', [
            'staff' => User::query()
                ->where('provider_id', $providerId)
                ->whereIn('role', self::STAFF_ROLES)
                ->orderBy('role')
                ->orderBy('name')
                ->get(),
            'assignments' => StaffAssignment::query()
                ->whereHas('route', fn ($q) => $q->where('provider_id', $providerId))
                ->with(['route', 'vehicle', 'driver', 'attendant'])
                ->orderBy('route_id')
                ->orderBy('shift')
                ->get(),
        ]);
    }

    public function create(): View
    {
        return view('staff.create', ['member' => null, 'roles' => self::STAFF_ROLES]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request) + $request->validate([
            'role' => ['required', Rule::in(self::STAFF_ROLES)],
            'password' => ['required', 'string', 'min:8'],
        ]);

        $member = User::create($data + ['provider_id' => $request->user()->provider_id, 'is_active' => true]);

        return redirect()->route('staff.index')->with('status', "{$member->name} added as {$member->roleLabel()}.");
    }

    public function edit(Request $request, User $staff): View
    {
        $this->authorizeMember($request, $staff);

        return view('staff.create', ['member' => $staff, 'roles' => self::STAFF_ROLES]);
    }

    public function update(Request $request, User $staff): RedirectResponse
    {
        $this->authorizeMember($request, $staff);

        $data = $this->validated($request, $staff) + ['is_active' => $request->boolean('is_active')];

        if ($request->filled('password')) {
            $data += $request->validate(['password' => ['string', 'min:8']]);
        }

        $staff->update($data);

        return redirect()->route('staff.index')->with('status', "{$staff->name} updated.");
    }

    public function destroy(Request $request, User $staff): RedirectResponse
    {
        $this->authorizeMember($request, $staff);

        $busy = StaffAssignment::query()->where('driver_id', $staff->id)->orWhere('attendant_id', $staff->id)->exists()
            || Trip::query()->where('driver_id', $staff->id)->orWhere('attendant_id', $staff->id)->exists()
            || PinLockClearance::query()->where('cleared_by', $staff->id)->exists()
            || \App\Models\HandoverCaseNote::query()->where('user_id', $staff->id)->exists()
            // Losing this name would let one person mark a child and release them alone.
            || \App\Models\BoardingEvent::query()->where('unattended_marked_by', $staff->id)->orWhere('handover_recorded_by', $staff->id)->exists();

        if ($busy) {
            return back()->withErrors(['staff' => "{$staff->name} has crew assignments or trip history, so they cannot be deleted. Mark them inactive instead."]);
        }

        $staff->delete();

        return redirect()->route('staff.index')->with('status', "{$staff->name} deleted.");
    }

    private function authorizeMember(Request $request, User $member): void
    {
        abort_unless($member->provider_id === $request->user()->provider_id
            && in_array($member->role, self::STAFF_ROLES, true), 404);
    }

    private function validated(Request $request, ?User $member = null): array
    {
        $request->merge(['phone' => $this->normalizePhone($request->input('phone'))]);

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', 'required_without:phone', Rule::unique('users', 'email')->ignore($member?->id)],
            'phone' => ['nullable', 'string', 'max:20', 'required_without:email', Rule::unique('users', 'phone')->ignore($member?->id)],
        ]);
    }
}
