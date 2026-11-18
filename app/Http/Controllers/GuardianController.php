<?php

namespace App\Http\Controllers;

use App\Models\Guardian;
use App\Models\Student;
use App\Services\GuardianPickupService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * SRS F5 (admin side): link guardians to students.
 * Routes are admin-only (role:admin); every record is also checked against the admin's provider.
 */
class GuardianController extends Controller
{
    public function index(Request $request): View
    {
        $guardians = Guardian::query()
            ->where('provider_id', $this->providerId($request))
            ->with(['user', 'students'])
            ->get()
            ->sortBy(fn (Guardian $guardian) => $guardian->user->name)
            ->values();

        return view('guardians.index', ['guardians' => $guardians]);
    }

    public function edit(Request $request, Guardian $guardian): View
    {
        $this->authorizeGuardian($request, $guardian);

        return view('guardians.edit', [
            'guardian' => $guardian->load(['user', 'students']),
            'students' => Student::query()
                ->where('provider_id', $guardian->provider_id)
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function updateStudents(Request $request, Guardian $guardian, GuardianPickupService $service): RedirectResponse
    {
        $this->authorizeGuardian($request, $guardian);

        $data = $request->validate([
            'student_ids' => ['nullable', 'array'],
            'student_ids.*' => ['integer', Rule::exists('students', 'id')->where('provider_id', $guardian->provider_id)],
        ]);

        try {
            $result = $service->syncStudents($guardian, $data['student_ids'] ?? []);
        } catch (DomainException $e) {
            return back()->withErrors(['student_ids' => $e->getMessage()]);
        }

        $message = "{$guardian->user->name}'s linked children were updated.";

        if ($result['pickups_removed'] > 0) {
            $message .= " {$result['pickups_removed']} pickup nomination(s) for unlinked children were removed.";
        }

        return redirect()->route('guardians.index')->with('status', $message);
    }

    private function providerId(Request $request): int
    {
        $providerId = $request->user()->provider_id;
        abort_if($providerId === null, 403);

        return $providerId;
    }

    /** 404 unless the guardian belongs to the signed-in admin's provider. */
    private function authorizeGuardian(Request $request, Guardian $guardian): void
    {
        abort_unless($guardian->provider_id === $this->providerId($request), 404);
    }
}
