<?php

namespace App\Http\Controllers;

use App\Models\TripStop;
use App\Models\User;
use App\Services\TripService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TripStopController extends Controller
{
    public function __construct(private TripService $trips) {}

    /** Only the office sets or corrects arrival times: they feed delay alerts and guardians' expected times. */
    private function mayChooseTimes(Request $request): bool
    {
        return $request->user()->hasRole(User::ROLE_ADMIN, User::ROLE_DISPATCHER);
    }

    public function markArrived(Request $request, TripStop $tripStop): RedirectResponse
    {
        $trip = $tripStop->trip;
        abort_unless($trip->canBeOperatedBy($request->user()), 403);

        // An optional time lets dispatch record an arrival reported by phone. Drivers and attendants
        // always get the real time: they cannot choose or change it.
        $data = $request->validate(['arrived_time' => ['nullable', 'date_format:H:i']]);
        abort_if(isset($data['arrived_time']) && ! $this->mayChooseTimes($request), 403, 'Only dispatch can set an arrival time.');
        $arrivedAt = isset($data['arrived_time'])
            ? CarbonImmutable::parse($trip->trip_date->toDateString().' '.$data['arrived_time'])
            : CarbonImmutable::now();

        try {
            $alert = $this->trips->recordStopArrival($tripStop, $arrivedAt);
        } catch (DomainException $e) {
            return back()->withErrors(['trip' => $e->getMessage()]);
        }

        $tripStop->refresh()->load('stop');
        $delay = $tripStop->delay_minutes;

        $message = match (true) {
            $alert !== null => "Reached {$tripStop->stop->name} {$delay} min late. A {$alert->severity} delay alert was raised and guardians were notified.",
            $delay !== null && $delay < 0 => "Reached {$tripStop->stop->name} ".abs($delay).' min early.',
            default => "Reached {$tripStop->stop->name} on time.",
        };

        return back()->with('status', $message);
    }

    /** Change a stop's recorded arrival time; expected times for the stops after it follow. */
    public function updateArrival(Request $request, TripStop $tripStop): RedirectResponse
    {
        $trip = $tripStop->trip;
        abort_unless($trip->canBeOperatedBy($request->user()) && $this->mayChooseTimes($request), 403);

        $data = $request->validate(['arrived_time' => ['required', 'date_format:H:i']]);
        $arrivedAt = CarbonImmutable::parse($trip->trip_date->toDateString().' '.$data['arrived_time']);

        try {
            $alert = $this->trips->correctStopArrival($tripStop, $arrivedAt);
        } catch (DomainException $e) {
            return back()->withErrors(['arrived_time' => $e->getMessage()]);
        }

        $tripStop->refresh()->load('stop');
        $delay = (int) $tripStop->delay_minutes;
        $timing = match (true) {
            $delay > 0 => "{$delay} min late",
            $delay < 0 => abs($delay).' min early',
            default => 'on time',
        };

        $message = "Arrival at {$tripStop->stop->name} changed to {$tripStop->arrived_at->format('g:i A')} ({$timing}). Expected times for the next stops were updated.";
        if ($alert) {
            $message .= " A {$alert->severity} delay alert is open.";
        }

        return back()->with('status', $message);
    }
}
