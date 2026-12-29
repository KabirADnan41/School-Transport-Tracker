@extends('layouts.app')

@php
    $statusTone = ['scheduled' => 'gray', 'in_progress' => 'blue', 'completed' => 'green', 'cancelled' => 'red'];
    $severityTone = ['minor' => 'amber', 'major' => 'orange', 'critical' => 'red'];
    $threshold = config('transport.delay.alert_minutes');
    $running = $trip->status === \App\Models\Trip::STATUS_IN_PROGRESS;
@endphp

@section('content')
<div class="space-y-4">
    <a href="{{ route('trips.index', ['date' => $trip->trip_date->toDateString()]) }}" class="text-sm text-gray-600 hover:underline">&larr; All trips</a>

    <div class="flex flex-wrap items-start justify-between gap-4 rounded-xl bg-white p-6 shadow">
        <div>
            <div class="flex items-center gap-2">
                <h1 class="text-2xl font-bold">{{ $trip->route->name }}</h1>
                @include('partials.badge', ['tone' => $statusTone[$trip->status] ?? 'gray', 'label' => str_replace('_', ' ', ucfirst($trip->status))])
            </div>
            <p class="mt-1 text-gray-600">
                <span class="capitalize">{{ $trip->shift }}</span> · {{ $trip->trip_date->format('l, j F Y') }}
            </p>
            <dl class="mt-3 grid grid-cols-2 gap-x-6 gap-y-1 text-sm sm:grid-cols-4">
                <div><dt class="text-gray-500">Vehicle</dt><dd class="font-medium">{{ $trip->vehicle->registration_number }}</dd></div>
                <div><dt class="text-gray-500">Driver</dt><dd class="font-medium">{{ $trip->driver?->name ?? '—' }}</dd></div>
                <div><dt class="text-gray-500">Attendant</dt><dd class="font-medium">{{ $trip->attendant?->name ?? '—' }}</dd></div>
                <div><dt class="text-gray-500">Started</dt><dd class="font-medium">{{ $trip->started_at?->format('g:i A') ?? '—' }}</dd></div>
            </dl>
        </div>

        @if ($canOperate)
            <div class="flex flex-wrap gap-2">
                @if (auth()->id() === $trip->driver_id || auth()->user()->hasRole(\App\Models\User::ROLE_ADMIN, \App\Models\User::ROLE_DISPATCHER))
                    <a href="{{ route('trips.checklist.index', $trip) }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold hover:bg-gray-100">Safety checklist</a>
                @endif
                @if (auth()->user()->hasRole(\App\Models\User::ROLE_ATTENDANT, \App\Models\User::ROLE_DISPATCHER))
                    <a href="{{ route('boarding.index', ['trip' => $trip->id]) }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold hover:bg-gray-100">Boarding</a>
                    <a href="{{ route('handover.index', ['trip' => $trip->id]) }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold hover:bg-gray-100">Handover &amp; exceptions</a>
                    <a href="{{ route('trips.arrival', $trip) }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold hover:bg-gray-100">Arrival &amp; head count</a>
                @endif
                @if (auth()->user()->hasRole(\App\Models\User::ROLE_DRIVER, \App\Models\User::ROLE_ATTENDANT, \App\Models\User::ROLE_DISPATCHER))
                    <a href="{{ route('incidents.create', ['trip' => $trip->id]) }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold hover:bg-gray-100">Report incident</a>
                @endif
                @if (auth()->id() === $trip->driver_id && in_array($trip->status, ['scheduled', 'in_progress'], true))
                    <a href="{{ route('trips.drive', $trip) }}" class="rounded-lg bg-gray-900 px-4 py-2 text-sm font-semibold text-amber-300 hover:bg-gray-800">Open driver mode</a>
                @endif
                @if ($trip->status === \App\Models\Trip::STATUS_SCHEDULED)
                    <form method="POST" action="{{ route('trips.start', $trip) }}">
                        @csrf
                        <button class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">Start trip</button>
                    </form>
                @elseif ($running)
                    <form method="POST" action="{{ route('trips.complete', $trip) }}">
                        @csrf
                        <button class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold hover:bg-gray-100"
                                @disabled(! $trip->canClose())>End trip</button>
                    </form>
                @endif
            </div>
        @endif
    </div>

    @if ($replacements !== null)
        <form method="POST" action="{{ route('trips.attendant', $trip) }}"
              class="flex flex-wrap items-end gap-3 rounded-xl border-2 border-red-200 bg-white p-5 shadow"
              onsubmit="return confirm('Assign this attendant to the trip?')">
            @csrf
            <div class="min-w-0 flex-1">
                <label for="attendant_id" class="block text-sm font-semibold">This trip has no working attendant</label>
                <select id="attendant_id" name="attendant_id" required
                        @error('attendant_id') aria-invalid="true" aria-describedby="attendant-error" @enderror
                        class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                    <option value="">{{ $replacements->isEmpty() ? 'No active attendant: add one on the Staff page' : 'Choose a replacement attendant' }}</option>
                    @foreach ($replacements as $replacement)
                        <option value="{{ $replacement->id }}">{{ $replacement->name }}</option>
                    @endforeach
                </select>
                @error('attendant_id')<p id="attendant-error" class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div class="min-w-0 flex-1">
                <label for="reason" class="block text-sm font-semibold">Reason (optional)</label>
                <input type="text" id="reason" name="reason" maxlength="200" value="{{ old('reason') }}"
                       @error('reason') aria-invalid="true" aria-describedby="replacement-reason-error" @enderror
                       class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                @error('reason')<p id="replacement-reason-error" class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <button type="submit" class="rounded-lg bg-gray-900 px-4 py-2 text-sm font-semibold text-white hover:bg-gray-700">Assign attendant</button>
        </form>
    @endif

    @if (auth()->id() === $trip->driver_id && in_array($trip->status, ['scheduled', 'in_progress'], true))
        <a href="{{ route('trips.drive', $trip) }}"
           class="flex items-center justify-between gap-4 rounded-xl border-4 border-gray-900 bg-amber-400 px-5 py-4 font-bold text-gray-900 shadow hover:bg-amber-300">
            <span>
                <span class="block text-lg">📍 Share your location: open driver mode</span>
                <span class="block text-sm font-medium">Your live location, the bus on the map, "Centre on me" and the Arrived button are there. This page does not send your location.</span>
            </span>
            <span class="text-2xl" aria-hidden="true">→</span>
        </a>
    @endif

    <section data-live-trip data-url="{{ route('trips.live', $trip) }}" class="overflow-hidden rounded-xl bg-white shadow">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-6 py-4">
            <h2 class="font-semibold">Live location</h2>
            <p class="text-xs text-gray-500" data-live-updated>Loading…</p>
        </div>
        <div class="grid lg:grid-cols-3">
            <div data-live-map class="h-72 lg:col-span-2 lg:h-80" role="img" aria-label="Map of the bus and its stops"></div>
            <div class="p-6" data-live-summary aria-live="polite"></div>
        </div>
    </section>

    <section class="rounded-xl bg-white shadow">
        <h2 class="border-b border-gray-100 px-6 py-4 font-semibold">Stops</h2>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-100 text-sm">
                <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                    <tr>
                        <th class="px-4 py-3">#</th>
                        <th class="px-4 py-3">Stop</th>
                        <th class="px-4 py-3">Scheduled</th>
                        <th class="px-4 py-3">Expected</th>
                        <th class="px-4 py-3">Reached</th>
                        <th class="px-4 py-3">Delay</th>
                        @if ($canOperate && $running)<th class="px-4 py-3"><span class="sr-only">Action</span></th>@endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($trip->tripStops as $tripStop)
                        <tr>
                            <td class="px-4 py-3 tabular-nums text-gray-500">{{ $tripStop->stop_order }}</td>
                            <td class="px-4 py-3 font-medium">{{ $tripStop->stop->name }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ $tripStop->scheduledAt()?->format('g:i A') ?? '—' }}</td>
                            <td class="px-4 py-3 tabular-nums" data-expected-for="{{ $tripStop->id }}">{{ $tripStop->arrived_at ? '—' : ($expected[$tripStop->id] ?? '—') }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ $tripStop->arrived_at?->format('g:i A') ?? '—' }}</td>
                            <td class="px-4 py-3">
                                @if ($tripStop->delay_minutes === null)
                                    <span class="text-gray-400">—</span>
                                @elseif ($tripStop->delay_minutes > $threshold)
                                    @include('partials.badge', ['tone' => $severityTone[\App\Models\Alert::severityFor($tripStop->delay_minutes)], 'label' => "+{$tripStop->delay_minutes} min"])
                                @elseif ($tripStop->delay_minutes > 0)
                                    <span class="text-gray-600">+{{ $tripStop->delay_minutes }} min</span>
                                @else
                                    @include('partials.badge', ['tone' => 'green', 'label' => 'On time'])
                                @endif
                            </td>
                            @if ($canOperate && $running)
                                <td class="px-4 py-3">
                                    @unless ($tripStop->arrived_at)
                                        <form method="POST" action="{{ route('trip-stops.arrive', $tripStop) }}" class="flex items-center justify-end gap-2">
                                            @csrf
                                            @if ($canSetTimes)
                                                <label class="text-xs text-gray-500">
                                                    <span class="sr-only">Arrival time (optional)</span>
                                                    <input type="time" name="arrived_time" class="rounded-lg border border-gray-300 px-2 py-1 text-sm"
                                                           title="Leave empty to use the current time">
                                                </label>
                                            @endif
                                            <button class="rounded-lg bg-gray-900 px-3 py-1.5 text-xs font-semibold text-white hover:bg-gray-700">Mark reached</button>
                                        </form>
                                    @elseif ($canSetTimes)
                                        {{-- Correcting an arrival recalculates the expected time of every later stop. --}}
                                        <form method="POST" action="{{ route('trip-stops.arrival.update', $tripStop) }}" class="flex items-center justify-end gap-2">
                                            @csrf
                                            @method('PATCH')
                                            <label class="text-xs text-gray-500">
                                                <span class="sr-only">Correct the arrival time at {{ $tripStop->stop->name }}</span>
                                                <input type="time" name="arrived_time" value="{{ $tripStop->arrived_at->format('H:i') }}" required
                                                       class="rounded-lg border border-gray-300 px-2 py-1 text-sm">
                                            </label>
                                            <button class="rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-semibold hover:bg-gray-100">Change time</button>
                                        </form>
                                    @endunless
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    @if ($alerts->isNotEmpty())
        <section class="rounded-xl bg-white p-6 shadow">
            <h2 class="font-semibold">Alerts</h2>
            <div class="mt-3 divide-y divide-gray-100">
                @foreach ($alerts as $alert)
                    <article class="py-4 first:pt-0 last:pb-0">
                        <div class="flex flex-wrap items-center gap-2">
                            @include('partials.badge', ['tone' => $severityTone[$alert->severity] ?? 'gray', 'label' => ucfirst($alert->severity)])
                            @include('partials.badge', ['tone' => $alert->status === 'resolved' ? 'green' : 'gray', 'label' => ucfirst($alert->status)])
                            <span class="text-xs text-gray-500">{{ $alert->updated_at->diffForHumans() }}</span>
                        </div>
                        <p class="mt-2">{{ $alert->message }}</p>
                        @include('partials.delay-causes', ['causes' => $alert->causes])
                    </article>
                @endforeach
            </div>
        </section>
    @endif

    @if ($roster->isNotEmpty())
        <section class="rounded-xl bg-white p-6 shadow">
            <h2 class="font-semibold">Riders by stop</h2>
            <div class="mt-3 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($trip->tripStops as $tripStop)
                    @continue(! $roster->has($tripStop->stop_id))
                    <div class="rounded-lg border border-gray-200 p-4">
                        <h3 class="text-sm font-semibold">{{ $tripStop->stop->name }}</h3>
                        <ul class="mt-2 space-y-1 text-sm">
                            @foreach ($roster[$tripStop->stop_id] as $student)
                                <li>{{ $student->name }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    @if ($suspendedStudents->isNotEmpty())
        <section class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900">
            <p class="font-semibold">Not on this trip: service suspended for unpaid dues</p>
            <p class="mt-1">{{ $suspendedStudents->pluck('name')->implode(', ') }}. Do not board them. Service returns as soon as the dues are paid.</p>
        </section>
    @endif
</div>

@include('partials.leaflet')
@endsection
