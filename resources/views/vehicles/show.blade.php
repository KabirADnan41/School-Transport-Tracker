@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-4xl space-y-6">
    <!-- Header -->
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <div class="flex items-center gap-2 text-sm text-gray-500">
                <a href="{{ route('vehicles.index') }}" class="hover:underline">Fleet</a>
                <span>&rsaquo;</span>
                <span class="font-medium text-gray-900">{{ $vehicle->registration_number }}</span>
            </div>
            <h1 class="mt-1 text-2xl font-bold font-mono text-gray-900">{{ $vehicle->registration_number }}</h1>
        </div>
        <div class="flex items-center gap-3">
            <a href="{{ route('vehicles.index') }}" class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                &larr; Back
            </a>
            <a href="{{ route('vehicles.edit', $vehicle) }}" class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">
                Edit Vehicle
            </a>
        </div>
    </div>

    @if ($vehicle->isExpired())
        <div class="rounded-xl border border-red-300 bg-red-50 p-4 text-red-800">
            <h2 class="text-sm font-bold">Fitness Certificate Expired on {{ $vehicle->fitness_expiry_date->format('j M Y') }}</h2>
            <p class="text-xs text-red-700 mt-1">This vehicle cannot be assigned to any routes or operated until a valid fitness certificate is recorded.</p>
        </div>
    @endif

    <!-- Specifications Grid -->
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <div class="rounded-xl bg-white p-5 shadow">
            <span class="text-xs font-medium text-gray-500 uppercase">Seating Capacity</span>
            <p class="mt-2 text-2xl font-bold text-gray-900">{{ $vehicle->capacity }} seats</p>
        </div>
        <div class="rounded-xl bg-white p-5 shadow">
            <span class="text-xs font-medium text-gray-500 uppercase">Fitness Expiry</span>
            <p class="mt-2 text-xl font-bold {{ $vehicle->isExpired() ? 'text-red-600' : 'text-gray-900' }}">
                {{ $vehicle->fitness_expiry_date ? $vehicle->fitness_expiry_date->format('j M Y') : 'N/A' }}
            </p>
            <span class="text-xs {{ $vehicle->isExpired() ? 'text-red-500' : 'text-green-600' }}">
                {{ $vehicle->isExpired() ? 'Expired' : 'Valid certificate' }}
            </span>
        </div>
        <div class="rounded-xl bg-white p-5 shadow">
            <span class="text-xs font-medium text-gray-500 uppercase">Operational Status</span>
            <p class="mt-2">
                @php
                    $statusTones = ['active' => 'green', 'maintenance' => 'orange', 'retired' => 'gray'];
                @endphp
                @include('partials.badge', [
                    'tone' => $statusTones[$vehicle->status] ?? 'gray',
                    'label' => ucfirst($vehicle->status)
                ])
            </p>
        </div>
    </div>

    <!-- Active Route Assignments -->
    <div class="rounded-xl bg-white shadow">
        <div class="border-b border-gray-200 px-6 py-4">
            <h2 class="text-lg font-semibold text-gray-800">Current Crew & Route Assignments</h2>
        </div>
        @if ($vehicle->staffAssignments->isEmpty())
            <div class="p-6 text-center text-gray-500 text-sm">
                This vehicle is currently not assigned to any route.
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">
                        <tr>
                            <th class="px-6 py-3">Route</th>
                            <th class="px-6 py-3">Shift</th>
                            <th class="px-6 py-3">Driver</th>
                            <th class="px-6 py-3">Attendant</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($vehicle->staffAssignments as $sa)
                            <tr class="hover:bg-gray-50">
                                <td class="px-6 py-3 font-medium">{{ $sa->route?->name }}</td>
                                <td class="px-6 py-3 capitalize">{{ $sa->shift }}</td>
                                <td class="px-6 py-3">{{ $sa->driver?->name ?? 'Unassigned' }}</td>
                                <td class="px-6 py-3">{{ $sa->attendant?->name ?? 'None' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <!-- Recent Trips -->
    <div class="rounded-xl bg-white shadow">
        <div class="border-b border-gray-200 px-6 py-4">
            <h2 class="text-lg font-semibold text-gray-800">Recent Trips (Last 10)</h2>
        </div>
        @if ($vehicle->trips->isEmpty())
            <div class="p-6 text-center text-gray-500 text-sm">
                No trips recorded for this vehicle yet.
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">
                        <tr>
                            <th class="px-6 py-3">Date</th>
                            <th class="px-6 py-3">Shift</th>
                            <th class="px-6 py-3">Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($vehicle->trips as $trip)
                            <tr class="hover:bg-gray-50">
                                <td class="px-6 py-3 font-medium">{{ $trip->trip_date->format('j M Y') }}</td>
                                <td class="px-6 py-3 capitalize">{{ $trip->shift }}</td>
                                <td class="px-6 py-3 capitalize">{{ str_replace('_', ' ', $trip->status) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endsection
