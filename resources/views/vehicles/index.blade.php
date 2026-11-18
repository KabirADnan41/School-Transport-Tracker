@extends('layouts.app')

@section('content')
<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-wrap items-center justify-between gap-4 rounded-xl bg-white p-6 shadow">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Fleet Management</h1>
            <p class="mt-1 text-sm text-gray-600">Track transport vehicles, seating capacities, and fitness certificate expiration dates.</p>
        </div>
        <div class="flex items-center gap-3">
            <a href="{{ route('vehicles.create') }}" class="inline-flex items-center rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 shadow hover:bg-amber-400">
                + Add Vehicle
            </a>
        </div>
    </div>

    <!-- Stat KPI Cards -->
    <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
        <div class="rounded-xl bg-white p-5 shadow">
            <span class="text-xs font-medium text-gray-500 uppercase">Total Fleet</span>
            <p class="mt-2 text-2xl font-bold text-gray-900">{{ $stats['total'] }}</p>
        </div>
        <div class="rounded-xl bg-white p-5 shadow">
            <span class="text-xs font-medium text-gray-500 uppercase">Active Buses</span>
            <p class="mt-2 text-2xl font-bold text-green-600">{{ $stats['active'] }}</p>
        </div>
        <div class="rounded-xl bg-white p-5 shadow">
            <span class="text-xs font-medium text-gray-500 uppercase">Fitness Valid</span>
            <p class="mt-2 text-2xl font-bold text-blue-600">{{ $stats['valid'] }}</p>
        </div>
        <div class="rounded-xl bg-white p-5 shadow {{ $stats['expired'] > 0 ? 'border-l-4 border-red-500' : '' }}">
            <span class="text-xs font-medium text-gray-500 uppercase">Expired Fitness</span>
            <p class="mt-2 text-2xl font-bold {{ $stats['expired'] > 0 ? 'text-red-600' : 'text-gray-400' }}">
                {{ $stats['expired'] }}
            </p>
            @if ($stats['expired'] > 0)
                <span class="text-xs text-red-600 font-medium">Cannot be assigned</span>
            @endif
        </div>
    </div>

    <!-- Fleet Table -->
    <div class="rounded-xl bg-white shadow">
        <div class="border-b border-gray-200 px-6 py-4 flex items-center justify-between">
            <h2 class="text-lg font-semibold text-gray-800">Vehicles ({{ $vehicles->count() }})</h2>
        </div>

        @if ($vehicles->isEmpty())
            <div class="p-8 text-center text-gray-500">
                <p>No vehicles found in fleet.</p>
                <a href="{{ route('vehicles.create') }}" class="mt-2 inline-block text-sm font-medium text-amber-600 hover:underline">Add your first vehicle</a>
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">
                        <tr>
                            <th class="px-6 py-3">Registration No.</th>
                            <th class="px-6 py-3">Capacity</th>
                            <th class="px-6 py-3">Fitness Certificate</th>
                            <th class="px-6 py-3">Assignable?</th>
                            <th class="px-6 py-3">Status</th>
                            <th class="px-6 py-3">Assigned Route(s)</th>
                            <th class="px-6 py-3 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($vehicles as $vehicle)
                            @php
                                $isExpired = $vehicle->isExpired();
                                $isExpiring = $vehicle->isExpiringSoon();
                                $canAssign = $vehicle->canBeAssigned();
                            @endphp
                            <tr class="hover:bg-gray-50 {{ $isExpired ? 'bg-red-50/40' : '' }}">
                                <td class="px-6 py-4 font-mono font-medium text-gray-900">
                                    <a href="{{ route('vehicles.show', $vehicle) }}" class="hover:text-amber-600 hover:underline">
                                        {{ $vehicle->registration_number }}
                                    </a>
                                </td>
                                <td class="px-6 py-4 tabular-nums">
                                    <span class="inline-flex items-center gap-1">
                                        💺 <strong>{{ $vehicle->capacity }}</strong> seats
                                    </span>
                                </td>
                                <td class="px-6 py-4">
                                    <div class="text-xs">
                                        <p class="font-medium text-gray-900">
                                            {{ $vehicle->fitness_expiry_date ? $vehicle->fitness_expiry_date->format('j M Y') : 'Not set' }}
                                        </p>
                                        @if ($isExpired)
                                            <span class="inline-flex items-center rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-800">
                                                Expired ({{ $vehicle->fitness_expiry_date->diffForHumans() }})
                                            </span>
                                        @elseif ($isExpiring)
                                            <span class="inline-flex items-center rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">
                                                Expires in {{ $vehicle->fitness_expiry_date->diffInDays(now()) }} day(s)
                                            </span>
                                        @else
                                            <span class="text-green-600 font-medium">Valid</span>
                                        @endif
                                    </div>
                                </td>
                                <td class="px-6 py-4">
                                    @if ($canAssign)
                                        <span class="inline-flex items-center rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-800">
                                            Yes
                                        </span>
                                    @else
                                        <span class="inline-flex items-center rounded-full bg-red-100 px-2 py-0.5 text-xs font-bold text-red-800" title="Vehicle with expired certificate cannot be assigned">
                                            Blocked (Expired)
                                        </span>
                                    @endif
                                </td>
                                <td class="px-6 py-4">
                                    @php
                                        $statusTones = ['active' => 'green', 'maintenance' => 'orange', 'retired' => 'gray'];
                                    @endphp
                                    @include('partials.badge', [
                                        'tone' => $statusTones[$vehicle->status] ?? 'gray',
                                        'label' => ucfirst($vehicle->status)
                                    ])
                                </td>
                                <td class="px-6 py-4 text-xs text-gray-600">
                                    @if ($vehicle->staffAssignments->isNotEmpty())
                                        @foreach ($vehicle->staffAssignments as $sa)
                                            <p>{{ $sa->route?->name }} ({{ ucfirst($sa->shift) }})</p>
                                        @endforeach
                                    @else
                                        <span class="text-gray-400">Unassigned</span>
                                    @endif
                                </td>
                                <td class="px-6 py-4 text-right">
                                    <div class="inline-flex items-center gap-3">
                                        <a href="{{ route('vehicles.show', $vehicle) }}" class="font-medium text-gray-600 hover:underline">
                                            View
                                        </a>
                                        <a href="{{ route('vehicles.edit', $vehicle) }}" class="font-medium text-amber-700 hover:underline">
                                            Edit
                                        </a>
                                        <form method="POST" action="{{ route('vehicles.destroy', $vehicle) }}" onsubmit="return confirm('Delete vehicle {{ $vehicle->registration_number }}?');">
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
</div>
@endsection
