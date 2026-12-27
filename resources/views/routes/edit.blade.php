@extends('layouts.app')

@section('content')
<div class="space-y-6">
    <!-- Breadcrumb & Header -->
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <div class="flex items-center gap-2 text-sm text-gray-500">
                <a href="{{ route('routes.index') }}" class="hover:underline">Routes</a>
                <span>&rsaquo;</span>
                <span class="font-medium text-gray-900">{{ $route->name }}</span>
            </div>
            <h1 class="mt-1 text-2xl font-bold text-gray-900">Edit Route: {{ $route->name }}</h1>
        </div>
        <div class="flex items-center gap-3">
            <a href="{{ route('routes.index') }}" class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                &larr; Back to Routes
            </a>
        </div>
    </div>

    <!-- Route Details Form -->
    <div class="rounded-xl bg-white p-6 shadow">
        <h2 class="text-lg font-semibold text-gray-800">Route Settings</h2>
        <form method="POST" action="{{ route('routes.update', $route) }}" class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-3">
            @csrf
            @method('PUT')

            <div>
                <label for="name" class="block text-xs font-medium text-gray-700">Route Name *</label>
                <input type="text" name="name" id="name" required value="{{ old('name', $route->name) }}"
                    class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-amber-500 focus:outline-none">
            </div>

            <div>
                <label for="monthly_fee" class="block text-xs font-medium text-gray-700">Monthly Transport Fee (BDT) *</label>
                <input type="number" step="0.01" min="0" name="monthly_fee" id="monthly_fee" required value="{{ old('monthly_fee', $route->monthly_fee) }}"
                    class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-amber-500 focus:outline-none">
            </div>

            <div class="flex flex-col justify-end">
                <div class="flex items-center gap-2 pb-2">
                    <input type="checkbox" name="is_active" id="is_active" value="1" {{ old('is_active', $route->is_active) ? 'checked' : '' }}
                        class="h-4 w-4 rounded border-gray-300 text-amber-600 focus:ring-amber-500">
                    <label for="is_active" class="text-sm font-medium text-gray-700">Active</label>
                </div>
            </div>

            <div class="sm:col-span-3 flex justify-end pt-2">
                <button type="submit" class="rounded-lg bg-gray-900 px-4 py-2 text-sm font-semibold text-white hover:bg-gray-800">
                    Save Route Settings
                </button>
            </div>
        </form>
    </div>

    <!-- Stops Ordering & Schedule Section -->
    <div class="rounded-xl bg-white shadow">
        <div class="border-b border-gray-200 px-6 py-4 flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="text-lg font-semibold text-gray-800">Route Stops & Timetable ({{ $route->routeStops->count() }})</h2>
                <p class="text-xs text-gray-500">Stops are ordered in sequence. Morning trips follow order 1 &rarr; N; Afternoon trips reverse order N &rarr; 1.</p>
            </div>
        </div>

        @if ($route->routeStops->isEmpty())
            <div class="p-8 text-center text-gray-500">
                <p>No stops have been attached to this route yet.</p>
                <p class="text-xs text-gray-400 mt-1">Use the form below to add your first stop with morning and afternoon arrival times.</p>
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">
                        <tr>
                            <th class="px-4 py-3 text-center w-16">Order</th>
                            <th class="px-4 py-3">Stop Name</th>
                            <th class="px-4 py-3">Morning Pickup</th>
                            <th class="px-4 py-3">Afternoon Dropoff</th>
                            <th class="px-4 py-3 text-center">Reorder</th>
                            <th class="px-4 py-3 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @php $totalStops = $route->routeStops->count(); @endphp
                        @foreach ($route->routeStops as $routeStop)
                            <tr class="hover:bg-gray-50">
                                <td class="px-4 py-4 text-center">
                                    <span class="inline-flex h-7 w-7 items-center justify-center rounded-full bg-amber-100 text-xs font-bold text-amber-800">
                                        {{ $routeStop->stop_order }}
                                    </span>
                                </td>
                                <td class="px-4 py-4">
                                    <p class="font-medium text-gray-900">{{ $routeStop->stop?->name }}</p>
                                    <p class="text-xs text-gray-400 font-mono">
                                        {{ number_format($routeStop->stop?->latitude, 4) }}, {{ number_format($routeStop->stop?->longitude, 4) }}
                                    </p>
                                </td>
                                <td class="px-4 py-4" colspan="2">
                                    <form method="POST" action="{{ route('routes.stops.update', [$route, $routeStop]) }}" class="flex items-center gap-4">
                                        @csrf
                                        @method('PUT')
                                        <div class="flex items-center gap-1.5">
                                            <span class="text-xs text-gray-400">AM:</span>
                                            <input type="time" name="morning_scheduled_time" aria-label="Morning pickup time at {{ $routeStop->stop?->name }}"
                                                value="{{ old('morning_scheduled_time', $routeStop->morning_scheduled_time ? substr($routeStop->morning_scheduled_time, 0, 5) : '') }}"
                                                class="rounded border border-gray-300 px-2 py-1 text-xs">
                                        </div>
                                        <div class="flex items-center gap-1.5">
                                            <span class="text-xs text-gray-400">PM:</span>
                                            <input type="time" name="afternoon_scheduled_time" aria-label="Afternoon dropoff time at {{ $routeStop->stop?->name }}"
                                                value="{{ old('afternoon_scheduled_time', $routeStop->afternoon_scheduled_time ? substr($routeStop->afternoon_scheduled_time, 0, 5) : '') }}"
                                                class="rounded border border-gray-300 px-2 py-1 text-xs">
                                        </div>
                                        <button type="submit" class="rounded bg-gray-100 px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-200">
                                            Save Time
                                        </button>
                                    </form>
                                </td>
                                <td class="px-4 py-4 text-center">
                                    <div class="inline-flex items-center gap-1">
                                        <!-- Move Up -->
                                        @if ($routeStop->stop_order > 1)
                                            <form method="POST" action="{{ route('routes.stops.move', [$route, $routeStop, 'up']) }}">
                                                @csrf
                                                <button type="submit" title="Move Up" class="rounded border border-gray-300 p-1 text-xs hover:bg-gray-100">
                                                    &uarr;
                                                </button>
                                            </form>
                                        @else
                                            <span class="p-1 text-xs text-gray-300 cursor-not-allowed">&uarr;</span>
                                        @endif

                                        <!-- Move Down -->
                                        @if ($routeStop->stop_order < $totalStops)
                                            <form method="POST" action="{{ route('routes.stops.move', [$route, $routeStop, 'down']) }}">
                                                @csrf
                                                <button type="submit" title="Move Down" class="rounded border border-gray-300 p-1 text-xs hover:bg-gray-100">
                                                    &darr;
                                                </button>
                                            </form>
                                        @else
                                            <span class="p-1 text-xs text-gray-300 cursor-not-allowed">&darr;</span>
                                        @endif
                                    </div>
                                </td>
                                <td class="px-4 py-4 text-right">
                                    <form method="POST" action="{{ route('routes.stops.remove', [$route, $routeStop]) }}" onsubmit="return confirm('Remove stop {{ $routeStop->stop?->name }} from this route?');">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="text-xs font-medium text-red-600 hover:underline">
                                            Remove
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <!-- Add Stop to Route Form -->
        <div class="border-t border-gray-200 bg-gray-50 p-6">
            <h3 class="text-sm font-semibold text-gray-800">Add Stop to this Route</h3>
            
            @if ($availableStops->isEmpty())
                <p class="mt-2 text-xs text-gray-500">
                    All currently registered stops have already been added to this route.
                    <a href="{{ route('routes.index') }}" class="text-amber-600 hover:underline font-medium">Create a new stop first</a>.
                </p>
            @else
                <form method="POST" action="{{ route('routes.stops.add', $route) }}" class="mt-3 flex flex-wrap items-end gap-3">
                    @csrf
                    <div class="flex-1 min-w-[200px]">
                        <label for="stop_id" class="block text-xs font-medium text-gray-700">Select Stop *</label>
                        <select name="stop_id" id="stop_id" required class="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm focus:border-amber-500 focus:outline-none">
                            <option value="">-- Choose a stop --</option>
                            @foreach ($availableStops as $avail)
                                <option value="{{ $avail->id }}" {{ old('stop_id') == $avail->id ? 'selected' : '' }}>
                                    {{ $avail->name }} ({{ number_format($avail->latitude, 3) }}, {{ number_format($avail->longitude, 3) }})
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label for="morning_scheduled_time" class="block text-xs font-medium text-gray-700">Morning Pickup Time</label>
                        <input type="time" name="morning_scheduled_time" id="morning_scheduled_time" value="{{ old('morning_scheduled_time') }}"
                            class="mt-1 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-amber-500 focus:outline-none">
                    </div>

                    <div>
                        <label for="afternoon_scheduled_time" class="block text-xs font-medium text-gray-700">Afternoon Dropoff Time</label>
                        <input type="time" name="afternoon_scheduled_time" id="afternoon_scheduled_time" value="{{ old('afternoon_scheduled_time') }}"
                            class="mt-1 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-amber-500 focus:outline-none">
                    </div>

                    <button type="submit" class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">
                        + Add to Route
                    </button>
                </form>
            @endif
        </div>
    </div>
</div>
@endsection
