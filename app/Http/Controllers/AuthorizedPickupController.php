<?php

namespace App\Http\Controllers;

use App\Models\AuthorizedPickup;
use App\Models\User;
use App\Services\GuardianPickupService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * SRS F5 (pickup list): guardians nominate people to collect their children; the
 * provider admin approves or rejects them.
 *
 * Route middleware decides the role (guardian adds/removes, admin approves/rejects,
 * both may list and view photos). Each action also checks ownership or provider.
 */
class AuthorizedPickupController extends Controller
{
    public function __construct(private GuardianPickupService $pickups) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $isAdmin = $user->hasRole(User::ROLE_ADMIN);

        $filter = $request->query('status');
        $filter = in_array($filter, AuthorizedPickup::STATUSES, true) ? $filter : null;

        $query = AuthorizedPickup::query()->with(['student', 'guardian.user']);

        if ($isAdmin) {
            $query->forProvider($this->providerId($request));
        } else {
            $query->where('guardian_id', $user->guardian?->id ?? 0);
        }

        $pickups = $query
            ->when($filter, fn ($q) => $q->where('approval_status', $filter))
            ->orderByRaw("case approval_status when 'pending' then 0 when 'approved' then 1 else 2 end")
            ->orderByDesc('id')
            ->get();

        return view('pickups.index', [
            'pickups' => $pickups,
            'isAdmin' => $isAdmin,
            'filter' => $filter,
        ]);
    }

    public function create(Request $request): View
    {
        $guardian = $request->user()->guardian;
        abort_unless($guardian, 403);

        return view('pickups.create', [
            'children' => $guardian->students()->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $guardian = $request->user()->guardian;
        abort_unless($guardian, 403);

        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:120'],
            'relation' => ['required', 'string', 'max:40'],
            'phone' => ['required', 'string', 'max:20', 'regex:/^(?=(?:\D*\d){6})[0-9+\-\s()]{6,20}$/'], // at least 6 digits
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $student = $guardian->students()->whereKey($data['student_id'])->first();

        if (! $student) {
            return back()->withErrors(['student_id' => 'Choose one of your own children.'])->withInput();
        }

        $pickup = $this->pickups->addPickup($guardian, $student, [
            'name' => trim($data['name']),
            'relation' => trim($data['relation']),
            'phone' => trim($data['phone']),
        ], $request->file('photo'));

        return redirect()->route('pickups.index')
            ->with('status', "{$pickup->name} was added for {$student->name}. Your provider admin must approve them before they can collect your child.");
    }

    public function destroy(Request $request, AuthorizedPickup $pickup): RedirectResponse
    {
        abort_unless($pickup->guardian_id === ($request->user()->guardian?->id ?? 0), 404);

        $this->pickups->removePickup($pickup);

        return redirect()->route('pickups.index')->with('status', "{$pickup->name} was removed.");
    }

    public function approve(Request $request, AuthorizedPickup $pickup): RedirectResponse
    {
        return $this->decide($request, $pickup, AuthorizedPickup::STATUS_APPROVED);
    }

    public function reject(Request $request, AuthorizedPickup $pickup): RedirectResponse
    {
        return $this->decide($request, $pickup, AuthorizedPickup::STATUS_REJECTED);
    }

    /** Stream a pickup photo from private storage to the owning guardian, the provider admin or the attendant at handover. */
    public function photo(Request $request, AuthorizedPickup $pickup): StreamedResponse
    {
        $pickup->loadMissing('guardian');
        $user = $request->user();

        $allowed = match (true) {
            $user->hasRole(User::ROLE_ADMIN) => $pickup->guardian->provider_id === $this->providerId($request),
            $user->hasRole(User::ROLE_ATTENDANT) => $pickup->viewableByAttendant($user),
            default => $pickup->guardian_id === ($user->guardian?->id ?? 0),
        };

        abort_unless($allowed, 404);

        $disk = Storage::disk(GuardianPickupService::PHOTO_DISK);
        abort_unless($pickup->photo_path && $disk->exists($pickup->photo_path), 404);

        return $disk->response($pickup->photo_path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function decide(Request $request, AuthorizedPickup $pickup, string $status): RedirectResponse
    {
        $pickup->loadMissing('guardian');
        abort_unless($pickup->guardian->provider_id === $this->providerId($request), 404);

        try {
            $this->pickups->review($pickup, $status);
        } catch (DomainException $e) {
            return back()->withErrors(['pickup' => $e->getMessage()]);
        }

        return back()->with('status', "{$pickup->name} was {$status}.");
    }

    private function providerId(Request $request): int
    {
        $providerId = $request->user()->provider_id;
        abort_if($providerId === null, 403);

        return $providerId;
    }
}
