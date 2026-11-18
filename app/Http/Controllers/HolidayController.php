<?php

namespace App\Http\Controllers;

use App\Models\Holiday;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * SRS F6 support: each provider's own holiday calendar. Trip generation skips these dates.
 * Routes are limited to admin and dispatcher (the roles that run trip generation); every
 * record is also checked against the signed-in user's provider.
 */
class HolidayController extends Controller
{
    public function index(Request $request): View
    {
        $holidays = Holiday::query()
            ->forProvider($this->providerId($request))
            ->orderByDesc('date')
            ->paginate(30);

        return view('holidays.index', ['holidays' => $holidays, 'today' => today()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $providerId = $this->providerId($request);

        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'name' => ['required', 'string', 'max:120'],
        ]);

        $duplicate = ValidationException::withMessages(['date' => 'That date is already a holiday.']);

        if (Holiday::query()->forProvider($providerId)->whereDate('date', $data['date'])->exists()) {
            throw $duplicate;
        }

        try {
            Holiday::create(['provider_id' => $providerId, 'date' => $data['date'], 'name' => trim($data['name'])]);
        } catch (UniqueConstraintViolationException) {
            throw $duplicate; // a concurrent request added the same date first
        }

        return redirect()->route('holidays.index')->with('status', "{$data['date']} was added as a holiday. No trips will be generated that day.");
    }

    public function destroy(Request $request, Holiday $holiday): RedirectResponse
    {
        abort_unless($holiday->provider_id === $this->providerId($request), 404);

        $holiday->delete();

        return redirect()->route('holidays.index')->with('status', 'Holiday removed. Trips can be generated for that day again.');
    }

    private function providerId(Request $request): int
    {
        $providerId = $request->user()->provider_id;
        abort_if($providerId === null, 403);

        return $providerId;
    }
}
