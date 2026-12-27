<?php

namespace App\Http\Controllers;

use App\Models\Incident;
use App\Models\Trip;
use App\Models\User;
use App\Services\IncidentService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * SRS F16: Incident reporting & resolution.
 *
 * Drivers, attendants and dispatchers report incidents (breakdown, accident, behavior)
 * with description and photo; dispatchers move incidents open -> in_progress -> resolved
 * with a required resolution note.
 */
class IncidentController extends Controller
{
    private const STATUS_FILTERS = ['all', ...Incident::STATUSES];

    public function __construct(private IncidentService $incidents) {}

    public function index(Request $request): View
    {
        $this->providerId($request);
        $user = $request->user();

        $statusFilter = in_array($request->query('status'), self::STATUS_FILTERS, true)
            ? $request->query('status')
            : 'all';

        $categoryFilter = array_key_exists((string) $request->query('category'), Incident::CATEGORIES)
            ? (string) $request->query('category')
            : 'all';

        $incidents = Incident::query()
            ->visibleTo($user)
            ->when($statusFilter !== 'all', fn ($q) => $q->where('status', $statusFilter))
            ->when($categoryFilter !== 'all', fn ($q) => $q->where('category', $categoryFilter))
            ->with(['trip.route', 'reporter', 'resolver'])
            ->orderByRaw("case status when 'open' then 0 when 'in_progress' then 1 else 2 end")
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        return view('incidents.index', [
            'incidents' => $incidents,
            'statusFilter' => $statusFilter,
            'statusFilters' => self::STATUS_FILTERS,
            'categoryFilter' => $categoryFilter,
            'categories' => Incident::CATEGORIES,
        ]);
    }

    public function create(Request $request): View
    {
        $this->providerId($request);
        $user = $request->user();

        $trips = Trip::query()
            ->visibleTo($user)
            ->with('route')
            ->orderByDesc('trip_date')
            ->orderByRaw("case when shift = 'morning' then 0 else 1 end")
            ->limit(30)
            ->get();

        $selectedTripId = $request->integer('trip') ?: null;

        return view('incidents.create', [
            'categories' => Incident::CATEGORIES,
            'trips' => $trips,
            'selectedTripId' => $selectedTripId,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->providerId($request);

        $data = $request->validate([
            'category' => ['required', Rule::in(array_keys(Incident::CATEGORIES))],
            'trip_id' => ['nullable', 'integer'],
            'description' => ['required', 'string', 'max:2000'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ]);

        $incident = $this->incidents->report($request->user(), $data, $request->file('photo'));

        return redirect()
            ->route('incidents.show', $incident)
            ->with('status', 'Incident reported. Dispatch has been notified.');
    }

    public function show(Request $request, Incident $incident): View
    {
        $this->authorizeVisible($request, $incident);
        $incident->load(['trip.route', 'trip.vehicle', 'reporter', 'resolver']);

        return view('incidents.show', [
            'incident' => $incident,
            'canManageStatus' => $request->user()->hasRole(User::ROLE_DISPATCHER),
        ]);
    }

    public function photo(Request $request, Incident $incident): StreamedResponse
    {
        $this->authorizeVisible($request, $incident);

        $disk = Storage::disk(IncidentService::PHOTO_DISK);
        abort_unless($incident->photo_path && $disk->exists($incident->photo_path), 404);

        return $disk->response($incident->photo_path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function markInProgress(Request $request, Incident $incident): RedirectResponse
    {
        $this->authorizeProvider($request, $incident);

        try {
            $this->incidents->markInProgress($incident);
        } catch (DomainException $e) {
            return back()->withErrors(['incident' => $e->getMessage()]);
        }

        return redirect()
            ->route('incidents.show', $incident)
            ->with('status', 'Incident marked as in progress.');
    }

    public function resolve(Request $request, Incident $incident): RedirectResponse
    {
        $this->authorizeProvider($request, $incident);

        $data = $request->validate([
            'resolution_note' => ['required', 'string', 'max:2000'],
        ], [
            'resolution_note.required' => 'A resolution note is required to resolve an incident.',
        ]);

        try {
            $this->incidents->resolve($incident, $request->user(), $data['resolution_note']);
        } catch (DomainException $e) {
            return back()->withErrors(['incident' => $e->getMessage()]);
        }

        return redirect()
            ->route('incidents.show', $incident)
            ->with('status', 'Incident resolved.');
    }

    private function authorizeProvider(Request $request, Incident $incident): void
    {
        abort_unless((int) $incident->provider_id === $this->providerId($request), 404);
    }

    private function authorizeVisible(Request $request, Incident $incident): void
    {
        $this->authorizeProvider($request, $incident);
        abort_unless($incident->isVisibleTo($request->user()), 404);
    }

    private function providerId(Request $request): int
    {
        $providerId = $request->user()->provider_id;
        abort_if($providerId === null, 403);

        return (int) $providerId;
    }
}
