@extends('layouts.app')

@php
    $select = 'mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 font-normal';
@endphp

@section('content')
<div class="mx-auto max-w-xl space-y-4">
    <a href="{{ route('staff.index') }}" class="text-sm text-gray-600 hover:underline">&larr; Staff &amp; crews</a>

    <form method="POST" action="{{ $assignment->exists ? route('assignments.update', $assignment) : route('assignments.store') }}" class="space-y-4 rounded-xl bg-white p-6 shadow">
        @csrf
        @if ($assignment->exists) @method('PUT') @endif
        <h1 class="text-2xl font-bold">{{ $assignment->exists ? 'Edit crew assignment' : 'Assign a crew' }}</h1>
        <p class="text-sm text-gray-600">Trips are generated every operating day from active assignments.</p>

        <div class="grid gap-4 sm:grid-cols-2">
            <label class="block text-sm font-medium">Route
                <select name="route_id" class="{{ $select }}" required>
                    @foreach ($routes as $route)
                        <option value="{{ $route->id }}" @selected(old('route_id', $assignment->route_id) == $route->id)>{{ $route->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block text-sm font-medium">Shift
                <select name="shift" class="{{ $select }}" required>
                    @foreach ($shifts as $shift)
                        <option value="{{ $shift }}" @selected(old('shift', $assignment->shift) === $shift)>{{ ucfirst($shift) }}</option>
                    @endforeach
                </select>
            </label>
        </div>

        <label class="block text-sm font-medium">Vehicle
            <select name="vehicle_id" class="{{ $select }}" required>
                @foreach ($vehicles as $vehicle)
                    <option value="{{ $vehicle->id }}" @selected(old('vehicle_id', $assignment->vehicle_id) == $vehicle->id)>{{ $vehicle->registration_number }} ({{ $vehicle->capacity }} seats)</option>
                @endforeach
            </select>
        </label>

        <div class="grid gap-4 sm:grid-cols-2">
            <label class="block text-sm font-medium">Driver
                <select name="driver_id" class="{{ $select }}" required>
                    @foreach ($drivers as $driver)
                        <option value="{{ $driver->id }}" @selected(old('driver_id', $assignment->driver_id) == $driver->id)>{{ $driver->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block text-sm font-medium">Attendant
                <select name="attendant_id" class="{{ $select }}" required>
                    <option value="">Choose an attendant</option>
                    @foreach ($attendants as $attendant)
                        <option value="{{ $attendant->id }}" @selected(old('attendant_id', $assignment->attendant_id) == $attendant->id)>{{ $attendant->name }}</option>
                    @endforeach
                </select>
            </label>
        </div>

        <label class="flex items-center gap-2 text-sm font-medium">
            <input type="hidden" name="is_active" value="0">
            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $assignment->is_active)) class="rounded border-gray-300"> Active
        </label>

        <div class="flex justify-end gap-2">
            <a href="{{ route('staff.index') }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-100">Cancel</a>
            <button class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">{{ $assignment->exists ? 'Save' : 'Assign crew' }}</button>
        </div>
    </form>
</div>
@endsection
