@extends('layouts.app')

@php
    $morning = $trip->shift === \App\Models\Trip::SHIFT_MORNING;
    $started = $trip->status !== \App\Models\Trip::STATUS_SCHEDULED;
@endphp

@section('content')
<div class="space-y-4">
    <a href="{{ route('trips.show', $trip) }}" class="text-sm text-gray-700 hover:underline">&larr; Trip details</a>

    <div class="rounded-xl bg-white p-6 shadow">
        <h1 class="text-2xl font-bold">Arrival &amp; head count</h1>
        <p class="mt-1 text-gray-600">
            {{ $trip->route->name }} · <span class="capitalize">{{ $trip->shift }}</span> · {{ $trip->trip_date->format('j M Y') }}
            · Vehicle {{ $trip->vehicle->registration_number }}
        </p>
        <p class="mt-2 text-sm font-medium">{{ $boardedCount }} boarded · {{ $droppedOff->count() }} dropped off</p>
    </div>

    <section class="space-y-3">
        <h2 class="text-lg font-semibold">Unaccounted children</h2>

        @forelse ($unaccounted as $event)
            <article class="rounded-xl border-2 border-red-200 bg-white p-5 shadow">
                <div class="flex flex-wrap items-center gap-2">
                    <h3 class="font-bold">{{ $event->student->name }}</h3>
                    @include('partials.badge', ['tone' => 'red', 'label' => $event->isUnattendedOpen() ? 'No one at stop · On van' : 'No drop-off recorded'])
                </div>
                <p class="mt-1 text-sm text-gray-600">Stop: {{ $event->stop?->name ?? $event->student->stop?->name ?? '—' }}</p>

                @if ($morning && $started)
                    <form method="POST" action="{{ route('handover.verify', $event) }}"
                          class="mt-3 grid gap-3 border-t border-gray-100 pt-3 sm:grid-cols-3 sm:items-end"
                          onsubmit="return confirm(@js("Record that {$event->student->name} has left the van?"))">
                        @csrf
                        <div>
                            <label for="pickup-{{ $event->id }}" class="block text-xs font-medium text-gray-700">Approved pickup person (optional)</label>
                            <select id="pickup-{{ $event->id }}" name="authorized_pickup_id" class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                                <option value="">None (specify in note)</option>
                                @foreach ($approvedPickups->get($event->student_id, []) as $pickup)
                                    <option value="{{ $pickup->id }}">{{ $pickup->name }} ({{ $pickup->relation }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="note-{{ $event->id }}" class="block text-xs font-medium text-gray-700">Where / to whom</label>
                            <input id="note-{{ $event->id }}" name="handover_note" type="text" maxlength="500"
                                   placeholder="e.g. Received by class teacher"
                                   class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <button type="submit" class="w-full rounded-lg bg-green-700 px-4 py-2 text-sm font-semibold text-white hover:bg-green-800">
                                Drop off {{ $event->student->name }}
                            </button>
                        </div>
                    </form>
                @else
                    <a href="{{ route('handover.index', ['trip' => $trip->id]) }}" class="mt-3 inline-block rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium hover:bg-gray-100">Record handover</a>
                @endif
            </article>
        @empty
            <div class="rounded-xl border border-dashed border-gray-300 bg-white p-6 text-center text-sm text-gray-600">
                {{ $boardedCount === 0 ? 'No child has been marked as boarded on this trip.' : 'Everyone who boarded is accounted for.' }}
            </div>
        @endforelse
    </section>

    @if ($undecided->isNotEmpty())
        <section class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900">
            <p class="font-semibold">Not marked boarded, absent or no-show</p>
            <p class="mt-1">{{ $undecided->pluck('student.name')->implode(', ') }}. The trip cannot be closed until every child is marked.</p>
            <a href="{{ route('boarding.index', ['trip' => $trip->id]) }}" class="mt-2 inline-block font-medium underline">Mark attendance</a>
        </section>
    @endif

    @if ($neverBoarded->isNotEmpty())
        <section class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900">
            <p class="font-semibold">Dropped off but never boarded</p>
            <p class="mt-1">{{ $neverBoarded->pluck('student.name')->implode(', ') }}. The trip cannot be closed until these records are corrected.</p>
        </section>
    @endif

    @if ($droppedOff->isNotEmpty())
        <section class="rounded-xl bg-white p-6 shadow">
            <h2 class="font-semibold">Dropped off</h2>
            <ul class="mt-2 divide-y divide-gray-100 text-sm">
                @foreach ($droppedOff as $event)
                    <li class="flex justify-between gap-3 py-2">
                        <span>{{ $event->student->name }}</span>
                        <span class="tabular-nums text-gray-600">{{ $event->dropped_off_at->format('g:i A') }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
@endsection
