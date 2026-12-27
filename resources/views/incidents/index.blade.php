@extends('layouts.app')

@use('App\Models\Incident')

@section('content')
@php
    $statusTone = ['open' => 'red', 'in_progress' => 'amber', 'resolved' => 'green'];
    $categoryTone = ['breakdown' => 'orange', 'accident' => 'red', 'behavior' => 'blue'];
@endphp
<div class="space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-4 rounded-xl bg-white p-6 shadow">
        <div>
            <a href="{{ route('dashboard') }}" class="text-sm text-gray-600 hover:underline">&larr; Dashboard</a>
            <h1 class="mt-1 text-2xl font-bold">Incidents</h1>
            <p class="mt-1 text-sm text-gray-600">
                Report breakdowns, accidents or student behavior incidents and track them through resolution.
            </p>
        </div>
        <a href="{{ route('incidents.create') }}" class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">
            Report incident
        </a>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <nav class="flex flex-wrap gap-2 text-sm" aria-label="Filter by status">
            @foreach ($statusFilters as $option)
                @php
                    $label = $option === Incident::STATUS_IN_PROGRESS ? 'In progress' : ucfirst($option);
                @endphp
                <a href="{{ route('incidents.index', ['status' => $option, 'category' => $categoryFilter]) }}"
                   @class([
                       'rounded-full px-3 py-1 font-medium',
                       'bg-gray-900 text-white' => $statusFilter === $option,
                       'bg-white text-gray-700 shadow-sm hover:bg-gray-100' => $statusFilter !== $option,
                   ])
                   @if ($statusFilter === $option) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>

        <nav class="flex flex-wrap gap-2 text-sm" aria-label="Filter by category">
            <a href="{{ route('incidents.index', ['status' => $statusFilter, 'category' => 'all']) }}"
               @class([
                   'rounded-full px-3 py-1 font-medium',
                   'bg-gray-900 text-white' => $categoryFilter === 'all',
                   'bg-white text-gray-700 shadow-sm hover:bg-gray-100' => $categoryFilter !== 'all',
               ])>All types</a>
            @foreach ($categories as $key => $label)
                <a href="{{ route('incidents.index', ['status' => $statusFilter, 'category' => $key]) }}"
                   @class([
                       'rounded-full px-3 py-1 font-medium',
                       'bg-gray-900 text-white' => $categoryFilter === $key,
                       'bg-white text-gray-700 shadow-sm hover:bg-gray-100' => $categoryFilter !== $key,
                   ])>{{ $label }}</a>
            @endforeach
        </nav>
    </div>

    @forelse ($incidents as $incident)
        <article class="flex flex-wrap items-start justify-between gap-4 rounded-xl bg-white p-5 shadow">
            <div class="min-w-0 flex-1 space-y-2">
                <div class="flex flex-wrap items-center gap-2">
                    @include('partials.badge', ['tone' => $categoryTone[$incident->category] ?? 'gray', 'label' => $incident->categoryLabel()])
                    @include('partials.badge', ['tone' => $statusTone[$incident->status] ?? 'gray', 'label' => $incident->statusLabel()])
                    @if ($incident->photo_path)
                        @include('partials.badge', ['tone' => 'gray', 'label' => 'Photo attached'])
                    @endif
                    <span class="text-xs text-gray-500">{{ $incident->created_at->format('j M Y, g:i A') }}</span>
                </div>

                <p class="text-sm font-medium text-gray-900">{{ \Illuminate\Support\Str::limit($incident->description, 180) }}</p>

                <p class="text-xs text-gray-500">
                    Reported by {{ $incident->reporter->name }} ({{ $incident->reporter->roleLabel() }})
                    @if ($incident->trip)
                        · Trip: {{ $incident->trip->route->name }} ({{ $incident->trip->shift }}, {{ $incident->trip->trip_date->format('j M Y') }})
                    @endif
                </p>

                @if ($incident->status === Incident::STATUS_RESOLVED && $incident->resolution_note)
                    <p class="rounded-lg bg-green-50 px-3 py-2 text-xs text-green-900">
                        Resolution: {{ $incident->resolution_note }}
                    </p>
                @endif
            </div>

            <a href="{{ route('incidents.show', $incident) }}" class="rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-semibold hover:bg-gray-100">
                Open
            </a>
        </article>
    @empty
        <div class="rounded-xl border border-dashed border-gray-300 bg-white p-10 text-center text-gray-600">
            No incidents match the selected filters.
        </div>
    @endforelse

    {{ $incidents->links() }}
</div>
@endsection
