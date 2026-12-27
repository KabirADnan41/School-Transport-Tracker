@extends('layouts.app')

@use('App\Models\Incident')

@section('content')
@php
    $statusTone = ['open' => 'red', 'in_progress' => 'amber', 'resolved' => 'green'];
    $categoryTone = ['breakdown' => 'orange', 'accident' => 'red', 'behavior' => 'blue'];
@endphp
<div class="mx-auto max-w-3xl space-y-4">
    <a href="{{ route('incidents.index') }}" class="text-sm text-gray-600 hover:underline">&larr; All incidents</a>

    <div class="rounded-xl bg-white p-6 shadow">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2">
                @include('partials.badge', ['tone' => $categoryTone[$incident->category] ?? 'gray', 'label' => $incident->categoryLabel()])
                @include('partials.badge', ['tone' => $statusTone[$incident->status] ?? 'gray', 'label' => $incident->statusLabel()])
            </div>
            <span class="text-xs text-gray-500">Reported {{ $incident->created_at->format('j M Y, g:i A') }}</span>
        </div>

        <h1 class="mt-3 text-2xl font-bold">{{ $incident->categoryLabel() }} incident #{{ $incident->id }}</h1>

        <dl class="mt-3 grid grid-cols-1 gap-3 text-sm sm:grid-cols-3">
            <div>
                <dt class="text-gray-500">Reported by</dt>
                <dd class="font-medium">{{ $incident->reporter->name }} ({{ $incident->reporter->roleLabel() }})</dd>
            </div>
            <div>
                <dt class="text-gray-500">Trip</dt>
                <dd class="font-medium">
                    @if ($incident->trip)
                        <a href="{{ route('trips.show', $incident->trip) }}" class="text-amber-700 hover:underline">
                            {{ $incident->trip->route->name }} · {{ ucfirst($incident->trip->shift) }} ({{ $incident->trip->trip_date->format('j M Y') }})
                        </a>
                    @else
                        —
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-gray-500">Vehicle</dt>
                <dd class="font-medium">{{ $incident->trip?->vehicle?->registration_number ?? '—' }}</dd>
            </div>
        </dl>

        <div class="mt-5 border-t border-gray-100 pt-4">
            <h2 class="text-sm font-semibold text-gray-700">Description</h2>
            <p class="mt-1 whitespace-pre-line text-sm text-gray-900">{{ $incident->description }}</p>
        </div>

        @if ($incident->photo_path)
            <div class="mt-5 border-t border-gray-100 pt-4">
                <h2 class="text-sm font-semibold text-gray-700">Photo</h2>
                <img src="{{ route('incidents.photo', $incident) }}" alt="Photo for incident #{{ $incident->id }}"
                     class="mt-2 max-h-96 rounded-lg border border-gray-200 object-contain">
            </div>
        @endif

        @if ($incident->in_progress_at || $incident->resolved_at)
            <dl class="mt-5 grid grid-cols-1 gap-3 border-t border-gray-100 pt-4 text-xs text-gray-600 sm:grid-cols-2">
                @if ($incident->in_progress_at)
                    <div>
                        <dt class="font-semibold">Marked in progress</dt>
                        <dd>{{ $incident->in_progress_at->format('j M Y, g:i A') }}</dd>
                    </div>
                @endif
                @if ($incident->resolved_at)
                    <div>
                        <dt class="font-semibold">Resolved</dt>
                        <dd>
                            {{ $incident->resolved_at->format('j M Y, g:i A') }}
                            @if ($incident->resolver) by {{ $incident->resolver->name }} @endif
                        </dd>
                    </div>
                @endif
            </dl>
        @endif

        @if ($incident->status === Incident::STATUS_RESOLVED)
            <div class="mt-5 rounded-lg border border-green-200 bg-green-50 p-4">
                <h2 class="text-sm font-semibold text-green-900">Resolution note</h2>
                <p class="mt-1 whitespace-pre-line text-sm text-green-900">{{ $incident->resolution_note }}</p>
            </div>
        @endif
    </div>

    @if ($canManageStatus && $incident->status !== Incident::STATUS_RESOLVED)
        <div class="rounded-xl bg-white p-6 shadow">
            <h2 class="text-lg font-semibold">Update status</h2>

            @if ($incident->canMoveToInProgress())
                <p class="mt-1 text-sm text-gray-600">Move this incident to in progress while it is being handled.</p>
                <form method="POST" action="{{ route('incidents.in-progress', $incident) }}" class="mt-4">
                    @csrf
                    <button type="submit" class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">
                        Mark in progress
                    </button>
                </form>
            @elseif ($incident->canResolve())
                <p class="mt-1 text-sm text-gray-600">Enter a resolution note describing how the incident was resolved.</p>
                <form method="POST" action="{{ route('incidents.resolve', $incident) }}" class="mt-4 space-y-3">
                    @csrf
                    <div>
                        <label for="resolution_note" class="block text-sm font-medium">Resolution note</label>
                        <textarea id="resolution_note" name="resolution_note" rows="3" required maxlength="2000"
                                  @error('resolution_note') aria-invalid="true" aria-describedby="resolution_note-error" @enderror
                                  placeholder="Explain what was done to resolve this incident..."
                                  class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">{{ old('resolution_note') }}</textarea>
                        @error('resolution_note')
                            <p id="resolution_note-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
                        @enderror
                    </div>
                    <button type="submit" class="rounded-lg bg-gray-900 px-4 py-2 text-sm font-semibold text-white hover:bg-gray-700">
                        Resolve incident
                    </button>
                </form>
            @endif
        </div>
    @endif
</div>
@endsection
