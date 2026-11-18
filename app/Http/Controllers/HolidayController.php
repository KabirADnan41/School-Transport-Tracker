<?php

namespace App\Http\Controllers;

use App\Models\Holiday;
use App\Models\Trip;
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
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
            // Refused: control characters (\p{Cc}: newlines, tabs, NUL, DEL, C1) and Unicode line/paragraph
            // separators (\p{Zl}, \p{Zp}); the name is echoed into line-based output. Format characters such
            // as the zero-width joiners Bengali text needs stay allowed. \z, not $, so a trailing "\n" fails too.
            'name' => ['required', 'string', 'max:120', 'regex:/^[^\p{Cc}\p{Zl}\p{Zp}]+\z/u'],
        ], [
            'name.regex' => 'The name must not contain line breaks or other control or invisible separator characters.',
        ]);

        $duplicate = ValidationException::withMessages(['date' => 'That date is already a holiday.']);

        if (Holiday::query()->forProvider($providerId)->whereDate('date', $data['date'])->exists()) {
            throw $duplicate;
        }

        try {
            Holiday::create(['provider_id' => $providerId, 'date' => $data['date'], 'name' => $data['name']]);
        } catch (UniqueConstraintViolationException) {
            throw $duplicate; // a concurrent request added the same date first
        }

        // Adding a holiday only stops FUTURE generation; trips already made for the day stay as they are.
        $existing = Trip::query()
            ->where('provider_id', $providerId)
            ->whereDate('trip_date', $data['date'])
            ->where('status', '!=', Trip::STATUS_CANCELLED)
            ->count();

        $message = "{$data['date']} was added as a holiday. No new trips will be generated that day.";
        if ($existing > 0) {
            $message .= " {$existing} trip(s) already scheduled for that day were not changed.";
        }

        return redirect()->route('holidays.index')->with('status', $message);
    }

    public function destroy(Request $request, Holiday $holiday): RedirectResponse
    {
        abort_unless((int) $holiday->provider_id === $this->providerId($request), 404);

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
