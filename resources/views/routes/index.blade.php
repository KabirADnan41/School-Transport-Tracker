@extends('layouts.app')

@section('content')
<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-wrap items-center justify-between gap-4 rounded-xl bg-white p-6 shadow">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Route & Stop Management</h1>
            <p class="mt-1 text-sm text-gray-600">Configure transit routes, ordered stops, arrival timetables, and stop locations.</p>
        </div>
        <div class="flex items-center gap-3">
            <a href="{{ route('routes.create') }}" class="inline-flex items-center rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 shadow hover:bg-amber-400">
                + New Route
            </a>
        </div>
    </div>

    <!-- Routes Section -->
    <div class="rounded-xl bg-white shadow">
        <div class="border-b border-gray-200 px-6 py-4">
            <h2 class="text-lg font-semibold text-gray-800">Routes ({{ $routes->count() }})</h2>
        </div>

        @if ($routes->isEmpty())
            <div class="p-8 text-center text-gray-500">
                <p>No routes configured yet.</p>
                <a href="{{ route('routes.create') }}" class="mt-2 inline-block text-sm font-medium text-amber-600 hover:underline">Create your first route</a>
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">
                        <tr>
                            <th class="px-6 py-3">Route Name</th>
                            <th class="px-6 py-3">Monthly Fee</th>
                            <th class="px-6 py-3">Stops Order</th>
                            <th class="px-6 py-3">Students</th>
                            <th class="px-6 py-3">Status</th>
                            <th class="px-6 py-3 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($routes as $route)
                            <tr class="hover:bg-gray-50">
                                <td class="px-6 py-4 font-medium text-gray-900">
                                    <a href="{{ route('routes.edit', $route) }}" class="hover:text-amber-600 hover:underline">
                                        {{ $route->name }}
                                    </a>
                                </td>
                                <td class="px-6 py-4 tabular-nums">
                                    BDT {{ number_format($route->monthly_fee, 2) }}
                                </td>
                                <td class="px-6 py-4">
                                    <span class="inline-flex items-center rounded-full bg-blue-50 px-2.5 py-0.5 text-xs font-medium text-blue-700">
                                        {{ $route->route_stops_count }} stop(s)
                                    </span>
                                    @if ($route->routeStops->isNotEmpty())
                                        <p class="mt-1 truncate max-w-xs text-xs text-gray-500" title="{{ $route->routeStops->map(fn($rs) => $rs->stop?->name)->filter()->implode(' → ') }}">
                                            {{ $route->routeStops->map(fn($rs) => $rs->stop?->name)->filter()->implode(' → ') }}
                                        </p>
                                    @endif
                                </td>
                                <td class="px-6 py-4 tabular-nums text-gray-600">
                                    {{ $route->students_count }} enrolled
                                </td>
                                <td class="px-6 py-4">
                                    @include('partials.badge', [
                                        'tone' => $route->is_active ? 'green' : 'gray',
                                        'label' => $route->is_active ? 'Active' : 'Inactive'
                                    ])
                                </td>
                                <td class="px-6 py-4 text-right">
                                    <div class="inline-flex items-center gap-3">
                                        <a href="{{ route('routes.edit', $route) }}" class="font-medium text-amber-700 hover:underline">
                                            Edit & Order
                                        </a>
                                        <form method="POST" action="{{ route('routes.destroy', $route) }}" onsubmit="return confirm('Delete this route?');">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="font-medium text-red-600 hover:underline">
                                                Delete
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <!-- Stops Management Section -->
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <!-- New Stop Form -->
        <div class="rounded-xl bg-white p-6 shadow">
            <h2 class="text-lg font-semibold text-gray-800">Add New Stop Location</h2>
            <p class="mt-1 text-xs text-gray-500">Create a stop that can be added to any route.</p>

            <form method="POST" action="{{ route('stops.store') }}" class="mt-4 space-y-4">
                @csrf
                <div>
                    <label for="stop_name" class="block text-xs font-medium text-gray-700">Stop Name *</label>
                    <input type="text" name="name" id="stop_name" required value="{{ old('name') }}" placeholder="e.g. Dhanmondi 27" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-amber-500 focus:outline-none">
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label for="latitude" class="block text-xs font-medium text-gray-700">Latitude *</label>
                        <input type="number" step="any" name="latitude" id="latitude" required value="{{ old('latitude') }}" placeholder="23.7561" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-amber-500 focus:outline-none">
                    </div>
                    <div>
                        <label for="longitude" class="block text-xs font-medium text-gray-700">Longitude *</label>
                        <input type="number" step="any" name="longitude" id="longitude" required value="{{ old('longitude') }}" placeholder="90.3755" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-amber-500 focus:outline-none">
                    </div>
                </div>
                <button type="submit" class="w-full rounded-lg bg-gray-900 px-4 py-2 text-sm font-semibold text-white hover:bg-gray-800">
                    Create Stop
                </button>
            </form>
        </div>

        <!-- Stops Directory Table -->
        <div class="lg:col-span-2 rounded-xl bg-white shadow">
            <div class="border-b border-gray-200 px-6 py-4 flex items-center justify-between">
                <h2 class="text-lg font-semibold text-gray-800">Registered Stops ({{ $stops->count() }})</h2>
                <span class="text-xs text-gray-500">Stops with assigned students cannot be deleted</span>
            </div>

            @if ($stops->isEmpty())
                <div class="p-8 text-center text-gray-500">
                    No stops added yet. Create your first stop using the form.
                </div>
            @else
                <div class="overflow-x-auto max-h-96">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wider text-gray-500 sticky top-0">
                            <tr>
                                <th class="px-4 py-3">Stop Name</th>
                                <th class="px-4 py-3">Coordinates</th>
                                <th class="px-4 py-3">Routes</th>
                                <th class="px-4 py-3">Students</th>
                                <th class="px-4 py-3 text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach ($stops as $stop)
                                <tr class="hover:bg-gray-50">
                                    <td class="px-4 py-3 font-medium text-gray-900">{{ $stop->name }}</td>
                                    <td class="px-4 py-3 text-xs text-gray-500 font-mono">{{ number_format($stop->latitude, 4) }}, {{ number_format($stop->longitude, 4) }}</td>
                                    <td class="px-4 py-3 text-xs text-gray-600">{{ $stop->route_stops_count }} route(s)</td>
                                    <td class="px-4 py-3">
                                        @if ($stop->students_count > 0)
                                            <span class="inline-flex items-center rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800">
                                                {{ $stop->students_count }} student(s)
                                            </span>
                                        @else
                                            <span class="text-xs text-gray-400">None</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        <form method="POST" action="{{ route('stops.destroy', $stop) }}" onsubmit="return confirm('Delete stop {{ $stop->name }}?');">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" 
                                                class="text-xs font-medium {{ $stop->students_count > 0 ? 'text-gray-400 cursor-not-allowed' : 'text-red-600 hover:underline' }}"
                                                title="{{ $stop->students_count > 0 ? 'Cannot delete: students are assigned' : 'Delete stop' }}">
                                                Delete
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</div>
@endsection
