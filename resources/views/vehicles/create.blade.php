@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-2xl space-y-6">
    <div class="flex items-center justify-between">
        <h1 class="text-2xl font-bold text-gray-900">Add Vehicle to Fleet</h1>
        <a href="{{ route('vehicles.index') }}" class="text-sm font-medium text-gray-600 hover:text-gray-900">
            &larr; Back to Fleet
        </a>
    </div>

    <div class="rounded-xl bg-white p-6 shadow">
        <form method="POST" action="{{ route('vehicles.store') }}" class="space-y-5">
            @csrf

            <div>
                <label for="registration_number" class="block text-sm font-medium text-gray-700">Registration Number *</label>
                <input type="text" name="registration_number" id="registration_number" required value="{{ old('registration_number') }}" 
                    placeholder="e.g. DHAKA-METRO-BA-11-2345"
                    class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm uppercase focus:border-amber-500 focus:outline-none">
                <p class="mt-1 text-xs text-gray-500">Official motor vehicle registration number or license plate.</p>
            </div>

            <div>
                <label for="capacity" class="block text-sm font-medium text-gray-700">Seating Capacity (Passengers) *</label>
                <input type="number" min="1" max="150" name="capacity" id="capacity" required value="{{ old('capacity', 30) }}"
                    class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-amber-500 focus:outline-none">
                <p class="mt-1 text-xs text-gray-500">Maximum number of students that can be seated on this bus.</p>
            </div>

            <div>
                <label for="fitness_expiry_date" class="block text-sm font-medium text-gray-700">Fitness Certificate Expiry Date *</label>
                <input type="date" name="fitness_expiry_date" id="fitness_expiry_date" required value="{{ old('fitness_expiry_date') }}"
                    class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-amber-500 focus:outline-none">
                <p class="mt-1 text-xs text-amber-700">Important: Vehicles with an expired fitness certificate cannot be assigned to routes or run trips.</p>
            </div>

            <div>
                <label for="status" class="block text-sm font-medium text-gray-700">Operational Status *</label>
                <select name="status" id="status" required class="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm focus:border-amber-500 focus:outline-none">
                    <option value="active" {{ old('status', 'active') === 'active' ? 'selected' : '' }}>Active (In service)</option>
                    <option value="maintenance" {{ old('status') === 'maintenance' ? 'selected' : '' }}>Under Maintenance</option>
                    <option value="retired" {{ old('status') === 'retired' ? 'selected' : '' }}>Retired</option>
                </select>
            </div>

            <div class="pt-4 flex items-center justify-end gap-3 border-t border-gray-100">
                <a href="{{ route('vehicles.index') }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    Cancel
                </a>
                <button type="submit" class="rounded-lg bg-amber-500 px-5 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">
                    Save Vehicle
                </button>
            </div>
        </form>
    </div>
</div>
@endsection
