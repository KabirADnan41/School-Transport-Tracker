<?php

namespace App\Http\Controllers;

use App\Models\AbsenceRequest;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * SRS F12: planned absence requests.
 * Guardians report and cancel them before a cut-off time; dispatchers only read them.
 */
class AbsenceRequestController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $isGuardian = $user->hasRole(User::ROLE_GUARDIAN);
        $students = $isGuardian ? $this->childrenOf($user) : new Collection();

        $absences = AbsenceRequest::query()
            ->with(['student.route', 'guardian.user'])
            ->when(
                $isGuardian,
                // Either parent sees what was reported for a shared child.
                fn (Builder $q) => $q->whereIn('student_id', $students->modelKeys()),
                fn (Builder $q) => $q->whereHas('student', fn (Builder $s) => $s->where('provider_id', $user->provider_id)),
            )
            ->whereDate('end_date', '>=', today()->toDateString())
            ->orderBy('start_date')
            ->paginate(20);

        return view('guardian.absences', [
            'isGuardian' => $isGuardian,
            'students' => $students,
            'absences' => $absences,
            'cutoff' => AbsenceRequest::cutoffFor(today())->format('g:i A'),
            'firstDay' => now()->lt(AbsenceRequest::cutoffFor(today())) ? today() : today()->addDay(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $student = $this->childrenOf($user)->find($data['student_id']);
        abort_unless($student, 404);

        $start = CarbonImmutable::parse($data['start_date']);
        $end = CarbonImmutable::parse($data['end_date']);

        if (now()->gte(AbsenceRequest::cutoffFor($start))) {
            throw ValidationException::withMessages([
                'start_date' => 'It is past the cut-off time for that day. Choose a later date.',
            ]);
        }

        $maxDays = config('absence.max_days');

        if ($start->diffInDays($end) >= $maxDays) {
            throw ValidationException::withMessages(['end_date' => "One request can cover at most {$maxDays} days."]);
        }

        DB::transaction(function () use ($user, $student, $start, $end, $data) {
            // Locking the child stops two submissions both passing the overlap check.
            Student::query()->whereKey($student->id)->lockForUpdate()->first();

            $overlaps = AbsenceRequest::query()
                ->where('student_id', $student->id)
                ->where('status', AbsenceRequest::STATUS_ACTIVE)
                ->whereDate('start_date', '<=', $end->toDateString())
                ->whereDate('end_date', '>=', $start->toDateString())
                ->exists();

            if ($overlaps) {
                throw ValidationException::withMessages([
                    'start_date' => "{$student->name} already has an absence reported for some of those dates.",
                ]);
            }

            AbsenceRequest::create([
                'student_id' => $student->id,
                'guardian_id' => $user->guardian->id,
                'start_date' => $start,
                'end_date' => $end,
                'reason' => $data['reason'] ?? null,
                'status' => AbsenceRequest::STATUS_ACTIVE,
            ]);
        });

        return redirect()->route('absences.index')->with('status', "Absence reported for {$student->name}.");
    }

    public function cancel(Request $request, AbsenceRequest $absence): RedirectResponse
    {
        abort_unless($this->childrenOf($request->user())->contains('id', $absence->student_id), 404);

        if (! $absence->canBeCancelled()) {
            return back()->withErrors(['absence' => 'This absence can no longer be cancelled: the cut-off time has passed.']);
        }

        $absence->update(['status' => AbsenceRequest::STATUS_CANCELLED]);

        return back()->with('status', 'Absence cancelled.');
    }

    /** @return Collection<int, Student> */
    private function childrenOf(User $user): Collection
    {
        return $user->guardian
            ? $user->guardian->students()->where('students.provider_id', $user->provider_id)->orderBy('name')->get()
            : new Collection();
    }
}
