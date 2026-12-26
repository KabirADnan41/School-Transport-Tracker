@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-xl space-y-4">
    <a href="{{ route('trips.show', $trip) }}" class="text-sm text-gray-600 hover:underline">&larr; Back to trip</a>

    <div class="rounded-xl bg-white p-6 shadow">
        <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-2xl font-bold">Pre-trip safety checklist</h1>
            @if ($checklist)
                @include('partials.badge', ['tone' => $checklist->passed ? 'green' : 'red', 'label' => $checklist->passed ? 'Passed' : 'Failed'])
            @else
                @include('partials.badge', ['tone' => 'gray', 'label' => 'Not submitted'])
            @endif
        </div>
        <p class="mt-1 text-gray-600">
            {{ $trip->route->name }} · <span class="capitalize">{{ $trip->shift }}</span> · {{ $trip->trip_date->format('j M Y') }}
        </p>
        <p class="text-sm text-gray-600">
            Vehicle {{ $trip->vehicle->registration_number }} · Driver {{ $trip->driver?->name ?? '—' }}
        </p>
        @if ($checklist)
            <p class="mt-2 text-xs text-gray-500">Last submitted {{ $checklist->updated_at->format('j M Y, g:i A') }}</p>
        @endif
    </div>

    @if ($canSubmit)
        <form method="POST" action="{{ route('trips.checklist.store', $trip) }}" class="rounded-xl bg-white p-6 shadow">
            @csrf
            <p class="text-sm text-gray-600">Check each item and mark it. All five must be OK to pass.</p>

            <div class="mt-3 divide-y divide-gray-100">
                @foreach (\App\Models\TripChecklist::ITEMS as $field => $label)
                    @php $answer = (string) old($field, $checklist ? (int) $checklist->{$field} : ''); @endphp
                    <fieldset class="flex items-center justify-between gap-4 py-3">
                        <legend class="float-left font-medium">{{ $label }}</legend>
                        <div class="flex gap-4 text-sm">
                            <label class="flex items-center gap-1.5">
                                <input type="radio" name="{{ $field }}" value="1" required @checked($answer === '1')> OK
                            </label>
                            <label class="flex items-center gap-1.5">
                                <input type="radio" name="{{ $field }}" value="0" @checked($answer === '0')> Problem
                            </label>
                        </div>
                    </fieldset>
                @endforeach
            </div>

            <button class="mt-4 w-full rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">
                Submit checklist
            </button>
        </form>
    @elseif ($checklist)
        <ul class="divide-y divide-gray-100 rounded-xl bg-white px-6 py-2 shadow">
            @foreach (\App\Models\TripChecklist::ITEMS as $field => $label)
                <li class="flex items-center justify-between gap-4 py-3">
                    <span class="font-medium">{{ $label }}</span>
                    @include('partials.badge', ['tone' => $checklist->{$field} ? 'green' : 'red', 'label' => $checklist->{$field} ? 'OK' : 'Problem'])
                </li>
            @endforeach
        </ul>
    @else
        <div class="rounded-xl border border-dashed border-gray-300 bg-white p-8 text-center text-gray-600">
            The driver has not submitted the checklist for this trip.
        </div>
    @endif
</div>
@endsection
