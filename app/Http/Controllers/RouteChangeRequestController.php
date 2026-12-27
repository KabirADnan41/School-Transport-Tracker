<?php

namespace App\Http\Controllers;

use App\Models\Guardian;
use App\Models\Route;
use App\Models\RouteChangeRequest;
use App\Models\Student;
use App\Models\User;
use App\Services\RouteChangeService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * SRS F19: guardians request a route or stop change; the dispatcher approves or rejects.
 * Route middleware decides the role; each action checks ownership or provider.
 */
class RouteChangeRequestController extends Controller
{
    public function __construct(private RouteChangeService $changes) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $with = ['student.route', 'student.stop', 'route', 'stop'];

        if ($user->hasRole(User::ROLE_DISPATCHER)) {
            $query = RouteChangeRequest::query()->with($with)
                ->whereHas('student', fn ($q) => $q->where('provider_id', $user->provider_id));

            return view('dispatcher.requests', [
                'open' => (clone $query)->open()->orderBy('effective_date')->orderBy('id')->get(),
                // shortcut: newest 20 only; paginate if dispatchers need the full history.
                'closed' => (clone $query)->whereNotIn('id', (clone $query)->open()->pluck('id'))->latest('decided_at')->limit(20)->get(),
            ]);
        }

        $guardian = $this->guardian($request);
        $children = $guardian->students()->orderBy('name')->get();

        return view('guardian.route-change', [
            'children' => $children->where('status', '!=', Student::STATUS_INACTIVE),
            'routes' => Route::query()->where('provider_id', $guardian->provider_id)->where('is_active', true)
                ->with('routeStops.stop')->orderBy('name')->get(),
            'changes' => RouteChangeRequest::query()->with($with)->whereIn('student_id', $children->modelKeys())->latest('id')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $guardian = $this->guardian($request);
        $routeId = $request->integer('route_id');

        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'route_id' => ['required', 'integer', Rule::exists('routes', 'id')->where('provider_id', $guardian->provider_id)->where('is_active', true)],
            'stop_id' => ['required', 'integer', Rule::exists('route_stops', 'stop_id')->where('route_id', $routeId)],
            'effective_date' => ['required', 'date_format:Y-m-d', 'after:today'],
        ]);

        $student = $guardian->students()->whereKey($data['student_id'])->where('status', '!=', Student::STATUS_INACTIVE)->first();

        if (! $student) {
            return back()->withErrors(['student_id' => 'Choose one of your own enrolled children.'])->withInput();
        }

        if ($student->route_id === (int) $data['route_id'] && $student->stop_id === (int) $data['stop_id']) {
            return back()->withErrors(['stop_id' => "{$student->name} already uses that stop."])->withInput();
        }

        try {
            $this->changes->submit($guardian, $student->id, (int) $data['route_id'], (int) $data['stop_id'], $data['effective_date']);
        } catch (DomainException $e) {
            return back()->withErrors(['student_id' => $e->getMessage()])->withInput();
        }

        return redirect()->route('route-changes.index')->with('status', "Request sent for {$student->name}. The dispatcher will decide.");
    }

    public function approve(Request $request, RouteChangeRequest $routeChange): RedirectResponse
    {
        return $this->decide($request, $routeChange, 'approve', 'Approved. The student moves on the effective date.');
    }

    public function reject(Request $request, RouteChangeRequest $routeChange): RedirectResponse
    {
        return $this->decide($request, $routeChange, 'reject', 'Request rejected.');
    }

    private function decide(Request $request, RouteChangeRequest $change, string $action, string $done): RedirectResponse
    {
        abort_unless($change->student->provider_id === $request->user()->provider_id, 404);

        try {
            $this->changes->{$action}($change, $request->user());
        } catch (DomainException $e) {
            return back()->withErrors(['request' => $e->getMessage()]);
        }

        return back()->with('status', $done);
    }

    private function guardian(Request $request): Guardian
    {
        return $request->user()->guardian ?? abort(403);
    }
}
