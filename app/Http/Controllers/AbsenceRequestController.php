<?php

namespace App\Http\Controllers;

use App\Models\AbsenceRequest;
use App\Models\Guardian;
use App\Models\User;
use App\Services\AbsenceService;
use DomainException;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * SRS F12: guardians report and cancel absences for their own linked children;
 * dispatchers get a read-only list of their provider's absences.
 */
class AbsenceRequestController extends Controller
{
    public function __construct(private AbsenceService $absences) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $query = AbsenceRequest::query()->with('student');

        if ($user->hasRole(User::ROLE_DISPATCHER)) {
            abort_if($user->provider_id === null, 403);
            $children = null;
            $query->whereHas('student', fn ($q) => $q->where('provider_id', $user->provider_id));
        } else {
            $children = $this->children($this->guardian($request))->orderBy('name')->get();
            $query->whereIn('student_id', $children->modelKeys());
        }

        return view('guardian.absences', [
            'children' => $children,
            'absences' => $query->orderByDesc('start_date')->orderByDesc('id')->paginate(20),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $guardian = $this->guardian($request);

        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $student = $this->children($guardian)->whereKey($data['student_id'])->firstOrFail();

        $this->absences->report(
            $guardian,
            $student,
            $data['start_date'],
            $data['end_date'] ?? $data['start_date'],
            $data['reason'] ?? null,
        );

        return redirect()->route('absences.index')
            ->with('status', "Absence recorded for {$student->name}. The attendant will see them as absent.");
    }

    public function cancel(Request $request, AbsenceRequest $absence): RedirectResponse
    {
        // Either linked guardian may cancel, not only the one who reported it.
        abort_unless($this->children($this->guardian($request))->whereKey($absence->student_id)->exists(), 404);

        try {
            $this->absences->cancel($absence);
        } catch (DomainException $e) {
            return back()->withErrors(['absence' => $e->getMessage()]);
        }

        return redirect()->route('absences.index')->with('status', "Absence cancelled for {$absence->student->name}.");
    }

    private function guardian(Request $request): Guardian
    {
        $guardian = $request->user()->guardian;
        abort_unless($guardian, 403);

        return $guardian;
    }

    private function children(Guardian $guardian): BelongsToMany
    {
        return $guardian->students()->where('students.provider_id', $guardian->provider_id);
    }
}
