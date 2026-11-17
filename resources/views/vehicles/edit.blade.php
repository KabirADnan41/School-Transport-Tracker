@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-2xl space-y-6">
    <div class="flex items-center justify-between">
        <div>
            <div class="flex items-center gap-2 text-sm text-gray-500">
                <a href="{{ route('vehicles.index') }}" class="hover:underline">Fleet</a>
                <span>&rsaquo;</span>
                <span class="font-medium text-gray-900">{{ $vehicle->registration_number }}</span>
            </div>
            <h1 class="mt-1 text-2xl font-bold text-gray-900">Edit Vehicle</h1>
        </div>
        <a href="{{ route('vehicles.index') }}" class="text-sm font-medium text-gray-600 hover:text-gray-900">
            &larr; Back to Fleet
        </a>
    </div>

    @if ($vehicle->isExpired())
        <div class="rounded-xl border border-red-300 bg-red-50 p-4 text-red-800">
            <div class="flex items-center gap-3">
                <span class="text-xl">⚠️</span>
                <div>
                    <h2 class="text-sm font-bold">Fitness Certificate Expired</h2>
                    <p class="text-xs text-red-700 mt-0.5">
                        This vehicle's fitness certificate expired on {{ $vehicle->fitness_expiry_date->format('j M Y') }}.
                        Per transport safety regulations, an expired vehicle <strong>cannot be assigned</strong> to routes and will be skipped by trip generation.
                    </p>
                </div>
            </div>
        </div>
    @endif

    <div class="rounded-xl bg-white p-6 shadow">
        <form method="POST" action="{{ route('vehicles.update', $vehicle) }}" class="space-y-5">
            @csrf
            @method('PUT')

            <div>
                <label for="registration_number" class="block text-sm font-medium text-gray-700">Registration Number *</label>
                <input type="text" name="registration_number" id="registration_number" required 
                    value="{{ old('registration_number', $vehicle->registration_number) }}" 
                    class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm uppercase focus:border-amber-500 focus:outline-none">
            </div>

            <div>
                <label for="capacity" class="block text-sm font-medium text-gray-700">Seating Capacity (Passengers) *</label>
                <input type="number" min="1" max="150" name="capacity" id="capacity" required 
                    value="{{ old('capacity', $vehicle->capacity) }}"
                    class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-amber-500 focus:outline-none">
            </div>

            <div>
                <label for="fitness_expiry_date" class="block text-sm font-medium text-gray-700">Fitness Certificate Expiry Date *</label>
                <input type="date" name="fitness_expiry_date" id="fitness_expiry_date" required 
                    value="{{ old('fitness_expiry_date', $vehicle->fitness_expiry_date?->format('Y-m-d')) }}"
                    class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-amber-500 focus:outline-none">
                <p class="mt-1 text-xs text-gray-500">Update this date once the fitness certificate has been renewed.</p>
            </div>

            <div>
                <label for="status" class="block text-sm font-medium text-gray-700">Operational Status *</label>
                <select name="status" id="status" required class="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm focus:border-amber-500 focus:outline-none">
                    <option value="active" {{ old('status', $vehicle->status) === 'active' ? 'selected' : '' }}>Active (In service)</option>
                    <option value="maintenance" {{ old('status', $vehicle->status) === 'maintenance' ? 'selected' : '' }}>Under Maintenance</option>
                    <option value="retired" {{ old('status', $vehicle->status) === 'retired' ? 'selected' : '' }}>Retired</option>
                </select>
            </div>

            <div class="pt-4 flex items-center justify-end gap-3 border-t border-gray-100">
                <a href="{{ route('vehicles.index') }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    Cancel
                </a>
                <button type="submit" class="rounded-lg bg-gray-900 px-5 py-2 text-sm font-semibold text-white hover:bg-gray-800">
                    Update Vehicle
                </button>
            </div>
        </form>
    </div>
</div>
@endsection
