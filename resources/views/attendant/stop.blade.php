@extends('layouts.app')

@php
    use App\Models\BoardingEvent;
    use App\Models\Student;

    $markTone = ['boarded' => 'green', 'absent' => 'gray', 'no_show' => 'red'];
@endphp

@section('content')
<div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4 rounded-xl bg-white p-6 shadow">
        <div>
            <a href="{{ route('dashboard') }}" class="text-sm text-gray-600 hover:underline">&larr; Dashboard</a>
            <h1 class="mt-1 text-2xl font-bold">Boarding attendance</h1>
            <p class="mt-1 text-sm text-gray-600">
                {{ $canMark ? 'At each stop, mark every child as boarded, absent or no-show. Guardians are told at once.' : 'Who has boarded on the trips that are running now. A child marked boarded by mistake can be corrected here.' }}
            </p>
        </div>
        @if ($tripFilterId)
            <a href="{{ route('boarding.index') }}" class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium hover:bg-gray-100">
                Show all trips
            </a>
        @endif
    </div>

    @forelse ($trips as $trip)
        @php
            $roster = $rosters[$trip->id];
            $mayMark = $roster['mayMark'];
            $groups = $trip->tripStops->map(fn ($ts) => [$ts, "{$ts->stop_order}. {$ts->stop->name}", $roster['byStop']->get($ts->stop_id, collect()), false]);
            // Children whose stop this trip does not visit are marked through its first stop.
            if ($roster['elsewhere']->isNotEmpty() && $trip->tripStops->isNotEmpty()) {
                $groups->push([$trip->tripStops->first(), 'On this route but not at a stop on this trip', $roster['elsewhere'], true]);
            }
        @endphp
        <section class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-lg font-semibold">{{ $trip->route->name }} (<span class="capitalize">{{ $trip->shift }}</span>) · {{ $trip->trip_date->format('j M') }}</h2>
                <a href="{{ route('handover.index', ['trip' => $trip->id]) }}" class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-medium hover:bg-gray-100">
                    Handover &amp; exceptions
                </a>
            </div>

            @if ($mayMark && ! $canMark)
                <p class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                    No attendant is on this trip, so dispatch marks each child as boarded, absent or no-show.
                </p>
            @endif

            @foreach ($groups as [$tripStop, $heading, $children, $offTrip])
                <div class="rounded-xl bg-white p-5 shadow">
                    <h3 class="font-semibold">{{ $heading }}</h3>
                    <ul class="mt-2 divide-y divide-gray-100 text-sm">
                        @forelse ($children as $student)
                            @php
                                $event = $roster['events']->get($student->id);
                                $mark = $event?->boarding_status;
                                $marked = isset(BoardingEvent::BOARDING_MARKS[$mark]);
                                $active = $student->status === Student::STATUS_ACTIVE;
                                $onVan = $mark === BoardingEvent::BOARDING_BOARDED;
                                $planned = $roster['planned']->has($student->id);
                                $open = ! $event || ($event->handover_status === BoardingEvent::HANDOVER_PENDING && $event->dropped_off_at === null);
                            @endphp
                            <li class="flex flex-wrap items-center justify-between gap-3 py-3">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-medium">{{ $student->name }}</span>
                                    @if ($offTrip)
                                        <span class="text-gray-500">· Stop: {{ $student->stop?->name ?? 'none' }}</span>
                                    @endif
                                    @include('partials.badge', ['tone' => $markTone[$mark] ?? 'amber', 'label' => BoardingEvent::BOARDING_MARKS[$mark] ?? 'Not marked'])
                                    @if ($planned)
                                        @include('partials.badge', ['tone' => 'blue', 'label' => 'Planned absence'])
                                    @endif
                                    @if (! $active && $event)
                                        @include('partials.badge', ['tone' => 'red', 'label' => ucfirst($student->status).' · Check with dispatcher'])
                                    @elseif ($student->isSuspended())
                                        @include('partials.badge', ['tone' => 'red', 'label' => 'Suspended · Do not board'])
                                    @endif
                                    @unless ($open)
                                        @include('partials.badge', ['tone' => 'gray', 'label' => $event->dropped_off_at ? 'Handed over' : 'No one at stop'])
                                    @endunless
                                </div>

                                @if ($canMark && $open && $onVan)
                                    <p class="text-xs text-gray-600">Marked by mistake? Only dispatch can undo this: call dispatch.</p>
                                @elseif ($open && ($mayMark ? $active || $event : $onVan))
                                    <form method="POST" action="{{ route('boarding.mark', [$tripStop, $student]) }}" class="flex flex-wrap gap-2" role="group" aria-label="Mark {{ $student->name }}">
                                        @csrf
                                        @if (! $canMark && $onVan)
                                            @php $failed = (int) old('student') === $student->id && $errors->has('reason'); @endphp
                                            <input type="hidden" name="student" value="{{ $student->id }}">
                                            <div class="w-full">
                                                <input type="text" name="reason" maxlength="450" required
                                                       value="{{ $failed ? old('reason') : '' }}"
                                                       placeholder="Reason for this correction"
                                                       aria-label="Reason for correcting {{ $student->name }}"
                                                       @if ($failed) aria-invalid="true" aria-describedby="reason-error-{{ $student->id }}" @endif
                                                       class="min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                                                @if ($failed)
                                                    <p id="reason-error-{{ $student->id }}" class="mt-1 text-sm text-red-700">{{ $errors->first('reason') }}</p>
                                                @endif
                                            </div>
                                        @endif
                                        @foreach (BoardingEvent::BOARDING_MARKS as $value => $label)
                                            @continue($value === BoardingEvent::BOARDING_BOARDED && ! ($mayMark && ($active || $event)))
                                            @php
                                                // A reported absence is confirmed in one tap.
                                                $oneTap = ! $marked && (($value === BoardingEvent::BOARDING_BOARDED && $active)
                                                    || ($value === BoardingEvent::BOARDING_ABSENT && $planned));
                                                $caution = $value === BoardingEvent::BOARDING_BOARDED && ! $active ? "{$student->name} is {$student->status}. " : '';
                                            @endphp
                                            <button type="submit" name="status" value="{{ $value }}"
                                                    @disabled($value === $mark)
                                                    @unless ($oneTap)
                                                        onclick="return confirm({{ Js::from("{$caution}Mark {$student->name} as {$label}? The guardian will be notified.") }})"
                                                    @endunless
                                                    class="min-h-11 rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold hover:bg-gray-100 disabled:bg-gray-900 disabled:text-white">
                                                {{ $label }}
                                            </button>
                                        @endforeach
                                    </form>
                                @endif
                            </li>
                        @empty
                            <li class="py-2 text-gray-500">No children at this stop.</li>
                        @endforelse
                    </ul>
                </div>
            @endforeach
        </section>
    @empty
        <div class="rounded-xl border border-dashed border-gray-300 bg-white p-6 text-center text-sm text-gray-600">
            No trip is running now. Children can be marked once a trip has started.
        </div>
    @endforelse
</div>
@endsection
