@extends('layouts.app')

@php
    $statusTone = ['scheduled' => 'gray', 'in_progress' => 'blue', 'completed' => 'green', 'cancelled' => 'red'];
    $threshold = config('transport.delay.alert_minutes');
@endphp

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-4 rounded-xl bg-white p-6 shadow">
        <div>
            <h1 class="text-2xl font-bold">Trips</h1>
            <p class="mt-1 text-gray-600">{{ $date->format('l, j F Y') }}</p>
        </div>

        <div class="flex flex-wrap items-end gap-2">
            <a href="{{ route('trips.index', ['date' => $date->subDay()->toDateString()]) }}"
               class="rounded-lg border border-gray-300 px-3 py-2 text-sm hover:bg-gray-100" aria-label="Previous day">&larr;</a>
            <form method="GET" action="{{ route('trips.index') }}" class="flex items-end gap-2">
                <label class="text-sm">
                    <span class="sr-only">Date</span>
                    <input type="date" name="date" value="{{ $date->toDateString() }}"
                           class="rounded-lg border border-gray-300 px-3 py-2 text-sm">
                </label>
                <button class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium hover:bg-gray-100">Show</button>
            </form>
            <a href="{{ route('trips.index', ['date' => $date->addDay()->toDateString()]) }}"
               class="rounded-lg border border-gray-300 px-3 py-2 text-sm hover:bg-gray-100" aria-label="Next day">&rarr;</a>

            @if ($canGenerate)
                <form method="POST" action="{{ route('trips.generate') }}">
                    @csrf
                    <input type="hidden" name="date" value="{{ $date->toDateString() }}">
                    <button class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">
                        Generate trips for this day
                    </button>
                </form>
            @endif
        </div>
    </div>

    @if ($canGenerate)
        <p class="text-sm text-gray-500">
            Trips are generated automatically every day at 5:00 AM from the active crew assignments. Use the button to create them now or for a future date.
        </p>
    @endif

    @if ($trips->isEmpty())
        <div class="rounded-xl border border-dashed border-gray-300 bg-white p-10 text-center text-gray-600">
            No trips for this date.
        </div>
    @else
        {{-- relative: keeps the sr-only "Open" header text inside this scroller (it widened the whole page to 639px on a phone) --}}
        <div class="relative overflow-x-auto rounded-xl bg-white shadow">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                    <tr>
                        <th class="px-4 py-3">Route</th>
                        <th class="px-4 py-3">Shift</th>
                        <th class="px-4 py-3">Vehicle</th>
                        <th class="px-4 py-3">Driver</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3">Stops</th>
                        <th class="px-4 py-3">Delay</th>
                        <th class="px-4 py-3"><span class="sr-only">Open</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($trips as $trip)
                        @php
                            $reached = $trip->tripStops->whereNotNull('arrived_at')->count();
                            $maxDelay = $trip->maxDelay();
                        @endphp
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-3 font-medium">{{ $trip->route->name }}</td>
                            <td class="px-4 py-3 capitalize">{{ $trip->shift }}</td>
                            <td class="px-4 py-3">{{ $trip->vehicle->registration_number }}</td>
                            <td class="px-4 py-3">{{ $trip->driver?->name }}</td>
                            <td class="px-4 py-3">
                                @include('partials.badge', ['tone' => $statusTone[$trip->status] ?? 'gray', 'label' => str_replace('_', ' ', ucfirst($trip->status))])
                            </td>
                            <td class="px-4 py-3 tabular-nums">{{ $reached }}/{{ $trip->tripStops->count() }}</td>
                            <td class="px-4 py-3">
                                @if ($trip->open_alerts_count > 0 || $maxDelay >= $threshold)
                                    @include('partials.badge', ['tone' => $maxDelay >= config('transport.delay.critical_minutes') ? 'red' : 'orange', 'label' => $maxDelay > 0 ? "+{$maxDelay} min" : 'Late'])
                                @else
                                    <span class="text-gray-400">On time</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right">
                                @if (auth()->id() === $trip->driver_id && in_array($trip->status, ['scheduled', 'in_progress'], true))
                                    <a href="{{ route('trips.drive', $trip) }}" class="mr-3 rounded-lg bg-gray-900 px-3 py-1.5 font-semibold text-amber-300 hover:bg-gray-800">Drive</a>
                                @endif
                                <a href="{{ route('trips.show', $trip) }}" class="font-medium text-amber-700 hover:underline">Open</a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
