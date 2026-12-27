@extends('layouts.app')

@section('content')
<div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4 rounded-xl bg-white p-6 shadow">
        <div>
            <a href="{{ route('dashboard') }}" class="text-sm text-gray-600 hover:underline">&larr; Dashboard</a>
            <h1 class="mt-1 text-2xl font-bold">Handover &amp; Drop Exceptions</h1>
            <p class="mt-1 text-sm text-gray-600">
                @if ($isAttendant)
                    Verify child drop-offs with an approved pickup person, or mark "No one at stop" so the child stays safely on the van until final handover is recorded.
                @else
                    Monitor open unattended drop exceptions and record final handovers once children are safely collected.
                @endif
            </p>
        </div>
        @if ($tripFilterId)
            <a href="{{ route('handover.index') }}" class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium hover:bg-gray-100">
                Show all trips
            </a>
        @endif
    </div>

    {{-- Open unattended drop cases --}}
    <section class="space-y-3">
        <div class="flex items-center justify-between">
            <h2 class="text-lg font-semibold">Open unattended drop cases</h2>
            @include('partials.badge', [
                'tone' => $unattendedCases->isEmpty() ? 'green' : 'red',
                'label' => $unattendedCases->count().' open',
            ])
        </div>

        @forelse ($unattendedCases as $case)
            @php $pickups = $approvedPickups->get($case->student_id, collect()); @endphp
            <article class="rounded-xl border-2 border-red-200 bg-white p-5 shadow">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <h3 class="text-lg font-bold">{{ $case->student->name }}</h3>
                            @include('partials.badge', ['tone' => 'red', 'label' => 'Unattended · On van'])
                            @include('partials.badge', ['tone' => 'amber', 'label' => 'Case open'])
                        </div>
                        <p class="mt-1 text-sm text-gray-700">
                            {{ $case->trip->route->name }} (<span class="capitalize">{{ $case->trip->shift }}</span>)
                            · Stop: <span class="font-medium">{{ $case->stop?->name ?? $case->student->stop?->name ?? '—' }}</span>
                            · Vehicle {{ $case->trip->vehicle?->registration_number ?? '—' }}
                        </p>
                        <p class="mt-1 text-xs text-gray-500">
                            Marked unattended {{ $case->unattended_marked_at?->format('j M Y, g:i A') ?? '—' }}
                            @if ($case->unattendedMarkedBy)
                                by {{ $case->unattendedMarkedBy->name }}
                            @endif
                        </p>
                        @if ($case->unattended_note)
                            <p class="mt-2 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-900">
                                Note: {{ $case->unattended_note }}
                            </p>
                        @endif
                    </div>
                    <a href="{{ route('trips.show', $case->trip) }}" class="rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium hover:bg-gray-100">
                        View trip
                    </a>
                </div>

                <form method="POST" action="{{ route('handover.verify', $case) }}" class="mt-4 grid gap-3 border-t border-gray-100 pt-4 sm:grid-cols-3 sm:items-end">
                    @csrf
                    <div>
                        <label for="pickup-{{ $case->id }}" class="block text-xs font-medium text-gray-700">Approved pickup person (optional if handing to guardian/office)</label>
                        <select id="pickup-{{ $case->id }}" name="authorized_pickup_id" class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                            <option value="">Guardian / school office (specify in note)</option>
                            @foreach ($pickups as $pickup)
                                <option value="{{ $pickup->id }}">{{ $pickup->name }} ({{ $pickup->relation }} · {{ $pickup->phone }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="note-{{ $case->id }}" class="block text-xs font-medium text-gray-700">Final handover note</label>
                        <input id="note-{{ $case->id }}" name="handover_note" type="text" maxlength="500"
                               placeholder="e.g. Handed to mother at school gate"
                               class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                    </div>
                    <div class="flex justify-end">
                        <button type="submit" class="w-full rounded-lg bg-gray-900 px-4 py-2 text-sm font-semibold text-white hover:bg-gray-700 sm:w-auto">
                            Record final handover
                        </button>
                    </div>
                </form>
            </article>
        @empty
            <div class="rounded-xl border border-dashed border-gray-300 bg-white p-6 text-center text-sm text-gray-600">
                No open unattended drop cases.
            </div>
        @endforelse
    </section>

    {{-- Boarded children waiting for drop-off handover on active trips --}}
    @if ($pendingHandovers->isNotEmpty())
        <section class="space-y-3">
            <h2 class="text-lg font-semibold">Children on the van (pending handover)</h2>

            @foreach ($pendingHandovers as $event)
                @php $pickups = $approvedPickups->get($event->student_id, collect()); @endphp
                <article class="rounded-xl bg-white p-5 shadow">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="font-bold">{{ $event->student->name }}</h3>
                                @include('partials.badge', ['tone' => 'blue', 'label' => 'On van'])
                            </div>
                            <p class="mt-1 text-sm text-gray-600">
                                {{ $event->trip->route->name }} (<span class="capitalize">{{ $event->trip->shift }}</span>)
                                · Stop: <span class="font-medium">{{ $event->stop?->name ?? $event->student->stop?->name ?? '—' }}</span>
                            </p>
                        </div>
                    </div>

                    <div class="mt-4 grid gap-4 border-t border-gray-100 pt-4 lg:grid-cols-3">
                        <form method="POST" action="{{ route('handover.verify', $event) }}" class="grid gap-3 sm:grid-cols-3 sm:items-end lg:col-span-2">
                            @csrf
                            <div>
                                <label for="pending-pickup-{{ $event->id }}" class="block text-xs font-medium text-gray-700">Approved pickup person</label>
                                <select id="pending-pickup-{{ $event->id }}" name="authorized_pickup_id" class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                                    <option value="">Guardian / specify in note</option>
                                    @foreach ($pickups as $pickup)
                                        <option value="{{ $pickup->id }}">{{ $pickup->name }} ({{ $pickup->relation }})</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label for="pending-note-{{ $event->id }}" class="block text-xs font-medium text-gray-700">Handover note</label>
                                <input id="pending-note-{{ $event->id }}" name="handover_note" type="text" maxlength="500"
                                       placeholder="Optional if pickup selected"
                                       class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                            </div>
                            <div>
                                <button type="submit" class="w-full rounded-lg bg-green-700 px-4 py-2 text-sm font-semibold text-white hover:bg-green-800">
                                    Verify handover
                                </button>
                            </div>
                        </form>

                        @if ($isAttendant || ! $event->trip->hasAttendant())
                            <form method="POST" action="{{ route('handover.unattended', $event) }}" class="flex flex-wrap items-end gap-2 border-t border-gray-100 pt-3 lg:border-l lg:border-t-0 lg:pl-4 lg:pt-0">
                                @csrf
                                <div class="min-w-0 flex-1">
                                    <label for="unattended-note-{{ $event->id }}" class="block text-xs font-medium text-gray-700">If stop is unattended</label>
                                    <input id="unattended-note-{{ $event->id }}" name="unattended_note" type="text" maxlength="500"
                                           placeholder="Optional note (e.g. waited 5 min)"
                                           class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                                </div>
                                <button type="submit" class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">
                                    No one at stop
                                </button>
                            </form>
                        @endif
                    </div>
                </article>
            @endforeach
        </section>
    @endif

    {{-- Helper for attendants on active trips when boarding events have not yet been initialized --}}
    @if ($isAttendant && $unboardedByTrip->isNotEmpty())
        <section class="space-y-3">
            <h2 class="text-lg font-semibold">Route students on active trips (not yet marked on van)</h2>
            @foreach ($unboardedByTrip as $group)
                <div class="rounded-xl bg-white p-5 shadow">
                    <h3 class="font-semibold">{{ $group['trip']->route->name }} (<span class="capitalize">{{ $group['trip']->shift }}</span>)</h3>
                    <ul class="mt-3 divide-y divide-gray-100 text-sm">
                        @foreach ($group['students'] as $student)
                            @php $isAbsent = in_array($student->id, $group['absentIds']); @endphp
                            <li class="flex flex-wrap items-center justify-between gap-3 py-2">
                                <span>
                                    <span class="font-medium">{{ $student->name }}</span>
                                    <span class="text-gray-500">· Stop: {{ $student->stop?->name ?? '—' }}</span>
                                    @if ($isAbsent)
                                        @include('partials.badge', ['tone' => 'amber', 'label' => 'Absent (reported by guardian)'])
                                    @endif
                                    @if ($student->status !== \App\Models\Student::STATUS_ACTIVE)
                                        @include('partials.badge', ['tone' => 'red', 'label' => ucfirst($student->status).' · Check with dispatcher'])
                                    @endif
                                </span>
                                <form method="POST" action="{{ route('handover.board', [$group['trip'], $student]) }}"
                                      @if ($isAbsent) onsubmit="return confirm('This child was reported absent. Mark on van anyway?')"
                                      @elseif ($student->status !== \App\Models\Student::STATUS_ACTIVE) onsubmit="return confirm({{ Js::from("{$student->name} is {$student->status}. Mark on van anyway?") }})" @endif>
                                    @csrf
                                    <button type="submit" class="rounded-lg border border-gray-300 px-3 py-1 text-xs font-medium hover:bg-gray-100">
                                        Mark on van
                                    </button>
                                </form>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
        </section>
    @endif

    {{-- Resolved handovers history --}}
    @if ($resolvedHandovers->isNotEmpty())
        <section class="space-y-3">
            <h2 class="text-lg font-semibold">Recent recorded handovers</h2>
            <div class="relative overflow-x-auto rounded-xl bg-white shadow">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                        <tr>
                            <th class="px-4 py-3">Student</th>
                            <th class="px-4 py-3">Trip</th>
                            <th class="px-4 py-3">Case type</th>
                            <th class="px-4 py-3">Received by / Note</th>
                            <th class="px-4 py-3">Recorded by</th>
                            <th class="px-4 py-3">Handover time</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($resolvedHandovers as $resolved)
                            <tr>
                                <td class="px-4 py-3 font-medium">{{ $resolved->student->name }}</td>
                                <td class="px-4 py-3">{{ $resolved->trip->route->name }} ({{ $resolved->trip->shift }})</td>
                                <td class="px-4 py-3">
                                    @if ($resolved->unattended_marked_at)
                                        @include('partials.badge', ['tone' => 'green', 'label' => 'Unattended resolved'])
                                    @else
                                        @include('partials.badge', ['tone' => 'gray', 'label' => 'Normal handover'])
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-gray-700">
                                    {{ $resolved->pickup_name ? "{$resolved->pickup_name} ({$resolved->pickup_relation})" : '' }}
                                    @if ($resolved->pickup_name && $resolved->handover_note) · @endif
                                    {{ $resolved->handover_note }}
                                </td>
                                <td class="px-4 py-3 text-gray-600">{{ $resolved->handoverRecordedBy?->name ?? '—' }}</td>
                                <td class="px-4 py-3 tabular-nums text-gray-600">{{ $resolved->dropped_off_at?->format('j M, g:i A') ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>
@endsection
