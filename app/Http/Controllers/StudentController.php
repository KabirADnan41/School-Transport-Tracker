<?php

namespace App\Http\Controllers;

use App\Models\BoardingEvent;
use App\Models\Route;
use App\Models\Student;
use App\Models\Trip;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class StudentController extends Controller
{
    public function index(Request $request): View
    {
        $providerId = $request->user()->provider_id;
        $routeId = $request->integer('route_id') ?: null;
        $search = trim((string) $request->query('q'));

        $students = Student::query()
            ->where('provider_id', $providerId)
            ->when($routeId, fn ($q) => $q->where('route_id', $routeId))
            ->when($search !== '', fn ($q) => $q->where('name', 'like', '%'.$search.'%'))
            ->with(['route', 'stop'])
            ->orderBy('name')
            ->get();

        return view('students.index', [
            'students' => $students,
            'routes' => Route::query()->where('provider_id', $providerId)->orderBy('name')->get(),
            'routeId' => $routeId,
            'search' => $search,
        ]);
    }

    public function create(Request $request): View
    {
        return view('students.create', $this->formData($request, new Student(['status' => Student::STATUS_ACTIVE])));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        return DB::transaction(function () use ($request, $data) {
            if ($this->takesSeat($data) && ($error = Route::seatError($data['route_id'], joining: 1))) {
                return back()->withErrors(['route_id' => $error])->withInput();
            }

            $student = Student::create($data + [
                'provider_id' => $request->user()->provider_id,
                'suspension_source' => $data['status'] === Student::STATUS_SUSPENDED ? Student::SUSPENDED_BY_HAND : null,
            ]);

            return redirect()->route('students.index')->with('status', "{$student->name} enrolled.");
        });
    }

    public function edit(Request $request, Student $student): View
    {
        $this->ownedBy($student, $request);

        return view('students.edit', $this->formData($request, $student));
    }

    public function update(Request $request, Student $student): RedirectResponse
    {
        $this->ownedBy($student, $request);
        $data = $this->validated($request);

        return DB::transaction(function () use ($student, $data) {
            // Lock order is route, then student (as in RouteChangeService).
            if ($takesSeat = $this->takesSeat($data)) {
                Route::query()->lockForUpdate()->findOrFail($data['route_id']);
            }
            $student = Student::query()->lockForUpdate()->findOrFail($student->id);

            // A new seat is needed on a move, or when an inactive student comes back.
            if ($takesSeat && ($data['route_id'] !== $student->route_id || $student->status === Student::STATUS_INACTIVE)
                && ($error = Route::seatError($data['route_id'], joining: 1, studentId: $student->id))) {
                return back()->withErrors(['route_id' => $error])->withInput();
            }

            // Suspending from this form is by hand: unpaid-fee checks and payments will not lift it.
            // Choosing "active" again clears any suspension; billing may re-suspend if fees are still late.
            $data['suspension_source'] = $data['status'] === Student::STATUS_SUSPENDED
                ? ($student->isSuspended() ? $student->suspension_source : Student::SUSPENDED_BY_HAND)
                : null;

            $student->update($data);

            return redirect()->route('students.index')->with('status', "{$student->name} updated.");
        });
    }

    public function destroy(Request $request, Student $student): RedirectResponse
    {
        $this->ownedBy($student, $request);

        if ($student->invoices()->exists()) {
            return back()->withErrors(['student' => "{$student->name} has billing history, so they cannot be deleted. Set their status to inactive instead."]);
        }

        // Deleting cascades boarding records: a child on a van, or still unmarked on a running
        // trip's roster, would drop out of the F13 head count.
        // Lock the student first so a boarding cannot slip in between the check and the cascade.
        return DB::transaction(function () use ($student) {
            Student::query()->lockForUpdate()->findOrFail($student->id);

            $needed = BoardingEvent::query()
                ->where('student_id', $student->id)
                ->where(fn ($q) => $q
                    ->where(fn ($q) => $q->where('boarding_status', BoardingEvent::BOARDING_BOARDED)->whereNull('dropped_off_at'))
                    ->orWhere(fn ($q) => $q->where('boarding_status', BoardingEvent::BOARDING_PENDING)
                        ->whereHas('trip', fn ($q) => $q->where('status', Trip::STATUS_IN_PROGRESS))))
                ->lockForUpdate() // a locking read sees marks committed while we waited
                ->exists();

            if ($needed) {
                return back()->withErrors(['student' => "{$student->name} is on a running trip's roster or still on a van, so they cannot be deleted yet."]);
            }

            $student->delete();

            return redirect()->route('students.index')->with('status', "{$student->name} deleted.");
        });
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $providerId = $request->user()->provider_id;
        $routeId = $request->integer('route_id') ?: null;

        // An empty select means "not assigned": read it as null before validating.
        $request->merge(['route_id' => $routeId, 'stop_id' => $request->integer('stop_id') ?: null]);

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'grade' => ['nullable', 'string', 'max:20'],
            'status' => ['required', Rule::in([Student::STATUS_ACTIVE, Student::STATUS_SUSPENDED, Student::STATUS_INACTIVE])],
            'route_id' => ['nullable', 'integer', Rule::exists('routes', 'id')->where('provider_id', $providerId)],
            // A stop is only valid when it is on the chosen route.
            'stop_id' => ['nullable', 'integer', 'required_with:route_id', Rule::exists('route_stops', 'stop_id')->where('route_id', $routeId)],
        ]);
    }

    private function takesSeat(array $data): bool
    {
        return ($data['route_id'] ?? null) !== null && $data['status'] !== Student::STATUS_INACTIVE;
    }

    private function formData(Request $request, Student $student): array
    {
        $providerId = $request->user()->provider_id;

        return [
            'student' => $student,
            'routes' => Route::query()->where('provider_id', $providerId)->with('routeStops.stop')->orderBy('name')->get(),
        ];
    }
}
