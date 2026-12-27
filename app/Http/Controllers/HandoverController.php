<?php

namespace App\Http\Controllers;

use App\Models\AbsenceRequest;
use App\Models\AuthorizedPickup;
use App\Models\BoardingEvent;
use App\Models\Guardian;
use App\Models\Student;
use App\Models\Trip;
use App\Models\User;
use App\Services\HandoverService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * SRS F14: Verified handover (guardian PIN or approved pickup person).
 *
 * SRS F15: Unattended drop exception.
 *
 * Attendants (or dispatch, on a trip with no working attendant) mark "no one at stop" when
 * no authorized person is present; the child remains on the van, dispatchers and guardians are alerted, and the case stays open
 * until final handover is recorded by the attendant or dispatcher.
 */
class HandoverController extends Controller
{
    public function __construct(private HandoverService $handovers) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $providerId = $this->providerId($request);
        $isAttendant = $user->hasRole(User::ROLE_ATTENDANT);
        $tripFilterId = $request->integer('trip') ?: null;

        $scopeToActor = function ($query) use ($user, $isAttendant, $tripFilterId) {
            if ($isAttendant) {
                $query->whereHas('trip', fn ($q) => $q->where('attendant_id', $user->id));
            }
            if ($tripFilterId) {
                $query->where('trip_id', $tripFilterId);
            }
        };

        $unattendedCases = BoardingEvent::query()
            ->forProvider($providerId)
            ->where('handover_status', BoardingEvent::HANDOVER_UNATTENDED)
            ->whereNull('dropped_off_at')
            ->tap($scopeToActor)
            ->with(['trip.route', 'trip.vehicle', 'student.stop', 'student.guardians.user', 'stop', 'unattendedMarkedBy', 'caseNotes.user'])
            ->orderByDesc('unattended_marked_at')
            ->get();

        $pendingHandovers = BoardingEvent::query()
            ->forProvider($providerId)
            ->where('boarding_status', BoardingEvent::BOARDING_BOARDED)
            ->where('handover_status', BoardingEvent::HANDOVER_PENDING)
            ->whereNull('dropped_off_at')
            ->whereHas('trip', fn ($q) => $q->where('status', Trip::STATUS_IN_PROGRESS))
            ->tap($scopeToActor)
            ->with(['trip.route', 'trip.vehicle', 'student.stop', 'student.guardians.user', 'stop'])
            ->orderBy('trip_id')
            ->get();

        $resolvedHandovers = BoardingEvent::query()
            ->forProvider($providerId)
            ->where('handover_status', BoardingEvent::HANDOVER_VERIFIED)
            ->tap($scopeToActor)
            ->with(['trip.route', 'student', 'stop', 'verifiedGuardian.user', 'handoverRecordedBy', 'unattendedMarkedBy'])
            ->latest('dropped_off_at')
            ->limit(20)
            ->get();

        $activeTrips = Trip::query()
            ->visibleTo($user)
            ->where('status', Trip::STATUS_IN_PROGRESS)
            ->when($tripFilterId, fn ($q) => $q->whereKey($tripFilterId))
            ->with(['route', 'boardingEvents'])
            ->get();

        // Children on active trips not yet marked: a pending roster row, or no row at all.
        $unboardedByTrip = collect();
        if ($isAttendant) {
            foreach ($activeTrips as $trip) {
                [$pending, $marked] = $trip->boardingEvents
                    ->partition(fn (BoardingEvent $e) => $e->boarding_status === BoardingEvent::BOARDING_PENDING);
                $students = Student::query()
                    ->where('provider_id', $providerId)
                    // A rostered child stays listed even if moved, suspended or made inactive since.
                    ->where(fn ($q) => $q->whereIn('id', $pending->pluck('student_id'))
                        ->orWhere(fn ($q) => $q->where('route_id', $trip->route_id)->where('status', Student::STATUS_ACTIVE)))
                    ->whereNotIn('id', $marked->pluck('student_id'))
                    ->with('stop')
                    ->orderBy('name')
                    ->get();

                if ($students->isNotEmpty()) {
                    $absentIds = AbsenceRequest::query()
                        ->effectiveOn($trip->trip_date)
                        ->whereIn('student_id', $students->modelKeys())
                        ->pluck('student_id')
                        ->all();

                    $unboardedByTrip->put($trip->id, ['trip' => $trip, 'students' => $students, 'absentIds' => $absentIds]);
                }
            }
        }

        $studentIds = $unattendedCases->pluck('student_id')
            ->merge($pendingHandovers->pluck('student_id'))
            ->unique()
            ->values();

        $approvedPickups = $studentIds->isEmpty()
            ? collect()
            : AuthorizedPickup::query()
                ->whereIn('student_id', $studentIds)
                ->where('approval_status', AuthorizedPickup::STATUS_APPROVED)
                ->orderBy('name')
                ->get()
                ->groupBy('student_id');

        $lockedStudents = $isAttendant
            ? collect()
            : Student::query()
                ->where('provider_id', $providerId)
                ->whereHas('guardians', fn ($q) => $q->where('guardians.provider_id', $providerId)->where('pin_locked', true))
                ->orderBy('name')
                ->get();

        return view('attendant.handover', [
            'lockedStudents' => $lockedStudents,
            'unattendedCases' => $unattendedCases,
            'pendingHandovers' => $pendingHandovers,
            'resolvedHandovers' => $resolvedHandovers,
            'unboardedByTrip' => $unboardedByTrip,
            'approvedPickups' => $approvedPickups,
            'isAttendant' => $isAttendant,
            'tripFilterId' => $tripFilterId,
        ]);
    }

    public function markUnattended(Request $request, BoardingEvent $boardingEvent): RedirectResponse
    {
        $boardingEvent->loadMissing(['trip', 'student']);
        $user = $request->user();

        abort_unless((int) $boardingEvent->trip->provider_id === $this->providerId($request), 404);
        // Same rule as attendance: dispatch steps in only on a trip with no working attendant.
        abort_unless(
            ($user->hasRole(User::ROLE_ATTENDANT) && (int) $boardingEvent->trip->attendant_id === (int) $user->id)
                || ($user->hasRole(User::ROLE_DISPATCHER) && ! $boardingEvent->trip->hasAttendant()),
            403,
        );

        $data = $request->validate([
            'unattended_note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $this->handovers->markUnattended($boardingEvent, $user, $data['unattended_note'] ?? null);
        } catch (DomainException $e) {
            return back()->withErrors(['handover' => $e->getMessage()]);
        }

        return back()->with(
            'status',
            "{$boardingEvent->student->name} marked as no one at stop. Child stays on the van; this is on record for dispatch and the guardian.",
        );
    }

    public function verify(Request $request, BoardingEvent $boardingEvent): RedirectResponse
    {
        $boardingEvent->loadMissing(['trip', 'student']);
        $user = $request->user();

        abort_unless((int) $boardingEvent->trip->provider_id === $this->providerId($request), 404);

        $isAssignedAttendant = $user->hasRole(User::ROLE_ATTENDANT)
            && (int) $boardingEvent->trip->attendant_id === (int) $user->id;
        // Dispatch releases only to close an open unattended case, or when no working attendant can.
        $isDispatcherStandingIn = $user->hasRole(User::ROLE_DISPATCHER)
            && ($boardingEvent->isUnattendedOpen() || ! $boardingEvent->trip->hasAttendant());

        abort_unless($isAssignedAttendant || $isDispatcherStandingIn, 403);

        // Lets the page mark the right card's field when the handover is refused.
        $request->session()->flash('handover_event', $boardingEvent->id);

        $data = $request->validate([
            'pin' => ['nullable', 'digits:'.config('transport.handover.pin_digits'), 'prohibits:authorized_pickup_id'],
            'authorized_pickup_id' => ['nullable', 'integer'],
            'handover_note' => ['nullable', 'string', 'max:500'],
            'school_drop' => ['nullable', 'boolean'],
        ], ['pin.prohibits' => 'Use the guardian PIN or a pickup person, not both.']);

        $pickup = null;
        if (! empty($data['authorized_pickup_id'])) {
            $pickup = AuthorizedPickup::query()->find($data['authorized_pickup_id']);
            if (! $pickup) {
                return back()->withErrors(['authorized_pickup_id' => 'Choose an approved pickup person for this child.']);
            }
        }

        try {
            $this->handovers->recordFinalHandover(
                $boardingEvent,
                $user,
                $pickup,
                $data['handover_note'] ?? null,
                $data['pin'] ?? null,
                $request->boolean('school_drop'),
            );
        } catch (DomainException $e) {
            return back()->withErrors(['handover' => $e->getMessage()]);
        }

        return back()->with('status', "Final handover recorded for {$boardingEvent->student->name}.");
    }

    /** The guardian's own PIN for today. Nobody else can see it. */
    public function pin(Request $request): Response
    {
        $guardian = Guardian::query()
            ->where('user_id', $request->user()->id)
            ->where('provider_id', $this->providerId($request))
            ->with('students')
            ->firstOrFail();

        return response()
            ->view('guardian.handover-pin', ['guardian' => $guardian, 'pin' => $this->handovers->pinFor($guardian)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function note(Request $request, BoardingEvent $boardingEvent): RedirectResponse
    {
        abort_unless((int) $boardingEvent->trip->provider_id === $this->providerId($request), 404);

        $data = $request->validate(['case_note' => ['required', 'string', 'max:500']]);

        try {
            $this->handovers->addCaseNote($boardingEvent, $request->user(), $data['case_note']);
        } catch (DomainException $e) {
            return back()->withErrors(['handover' => $e->getMessage()]);
        }

        return back()->with('status', 'Note recorded. The child is still not handed over.');
    }

    public function unlock(Request $request, Student $student): RedirectResponse
    {
        abort_unless((int) $student->provider_id === $this->providerId($request), 404);

        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        try {
            $this->handovers->clearLock($student, $request->user(), $data['reason']);
        } catch (DomainException $e) {
            return back()->withErrors(['handover' => $e->getMessage()]);
        }

        return back()->with('status', "Handover lock cleared for {$student->name}.");
    }

    public function markBoarded(Request $request, Trip $trip, Student $student): RedirectResponse
    {
        $user = $request->user();
        $providerId = $this->providerId($request);

        abort_unless((int) $trip->provider_id === $providerId && (int) $student->provider_id === $providerId, 404);
        abort_unless($user->hasRole(User::ROLE_ATTENDANT) && (int) $trip->attendant_id === (int) $user->id, 403);

        try {
            $this->handovers->markBoardedOnVan($trip, $student, $user);
        } catch (DomainException $e) {
            return back()->withErrors(['handover' => $e->getMessage()]);
        }

        $warning = AbsenceRequest::query()->effectiveOn($trip->trip_date)->where('student_id', $student->id)->exists()
            ? ' Warning: the guardian had reported absent for this date. Please let the dispatcher know.'
            : '';

        return back()->with('status', "{$student->name} marked as boarded on the van.{$warning}{$student->notRidingWarning()}");
    }

    private function providerId(Request $request): int
    {
        $providerId = $request->user()->provider_id;
        abort_if($providerId === null, 403);

        return (int) $providerId;
    }
}
