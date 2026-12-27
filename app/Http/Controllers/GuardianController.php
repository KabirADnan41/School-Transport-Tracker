<?php

namespace App\Http\Controllers;

use App\Models\Guardian;
use App\Models\Student;
use App\Models\User;
use App\Services\GuardianPickupService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * SRS F5 (admin side): create guardian accounts and link guardians to students.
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

    public function create(): View
    {
        return view('guardians.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $providerId = $this->providerId($request);
        $request->merge(['phone' => $this->normalizePhone($request->input('phone'))]);

        // Only these fields come from the request; role and provider are set here.
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', 'required_without:phone', Rule::unique('users', 'email')],
            'phone' => ['nullable', 'string', 'max:20', 'required_without:email', Rule::unique('users', 'phone')],
            'password' => ['required', 'string', 'min:8'],
        ]);

        $guardian = DB::transaction(fn () => User::create(
            $data + ['provider_id' => $providerId, 'role' => User::ROLE_GUARDIAN, 'is_active' => true]
        )->guardian()->create(['provider_id' => $providerId]));

        return redirect()->route('guardians.edit', $guardian)
            ->with('status', "{$guardian->user->name}'s account was created. Now link their children.");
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
