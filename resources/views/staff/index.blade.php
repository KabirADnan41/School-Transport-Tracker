@extends('layouts.app')

@section('content')
<div class="space-y-4">
    <a href="{{ route('dashboard') }}" class="text-sm text-gray-600 hover:underline">&larr; Dashboard</a>

    <div class="flex flex-wrap items-end justify-between gap-4 rounded-xl bg-white p-6 shadow">
        <div>
            <h1 class="text-2xl font-bold">Staff &amp; crews</h1>
            <p class="mt-1 text-gray-600">Drivers, attendants and dispatchers, and who runs each route in each shift.</p>
        </div>
        <div class="flex gap-2">
            <a href="{{ route('assignments.create') }}" class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium hover:bg-gray-100">Assign a crew</a>
            <a href="{{ route('staff.create') }}" class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">Add staff</a>
        </div>
    </div>

    <section class="rounded-xl bg-white shadow">
        <h2 class="border-b border-gray-100 px-6 py-4 font-semibold">Crew assignments</h2>
        @if ($assignments->isEmpty())
            <p class="px-6 py-8 text-center text-gray-600">No crews assigned yet. Trips are only generated for routes with an active crew.</p>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-100 text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                        <tr>
                            <th class="px-4 py-3">Route</th>
                            <th class="px-4 py-3">Shift</th>
                            <th class="px-4 py-3">Vehicle</th>
                            <th class="px-4 py-3">Driver</th>
                            <th class="px-4 py-3">Attendant</th>
                            <th class="px-4 py-3">Status</th>
                            <th class="px-4 py-3"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($assignments as $assignment)
                            <tr>
                                <td class="px-4 py-3 font-medium">{{ $assignment->route->name }}</td>
                                <td class="px-4 py-3 capitalize">{{ $assignment->shift }}</td>
                                <td class="px-4 py-3">{{ $assignment->vehicle->registration_number }}</td>
                                <td class="px-4 py-3">{{ $assignment->driver->name }}</td>
                                <td class="px-4 py-3">{{ $assignment->attendant?->name ?? '—' }}</td>
                                <td class="px-4 py-3">@include('partials.badge', ['tone' => $assignment->is_active ? 'green' : 'gray', 'label' => $assignment->is_active ? 'Active' : 'Inactive'])</td>
                                <td class="px-4 py-3">
                                    <div class="flex justify-end gap-3">
                                        <a href="{{ route('assignments.edit', $assignment) }}" class="font-medium text-amber-700 hover:underline">Edit</a>
                                        <form method="POST" action="{{ route('assignments.destroy', $assignment) }}" onsubmit="return confirm('Remove this assignment?')">@csrf @method('DELETE')
                                            <button class="font-medium text-red-700 hover:underline">Remove</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section class="rounded-xl bg-white shadow">
        <h2 class="border-b border-gray-100 px-6 py-4 font-semibold">Staff</h2>
        @if ($staff->isEmpty())
            <p class="px-6 py-8 text-center text-gray-600">No staff yet.</p>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-100 text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                        <tr>
                            <th class="px-4 py-3">Name</th>
                            <th class="px-4 py-3">Role</th>
                            <th class="px-4 py-3">Email</th>
                            <th class="px-4 py-3">Phone</th>
                            <th class="px-4 py-3">Status</th>
                            <th class="px-4 py-3"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($staff as $member)
                            <tr>
                                <td class="px-4 py-3 font-medium">{{ $member->name }}</td>
                                <td class="px-4 py-3">{{ $member->roleLabel() }}</td>
                                <td class="px-4 py-3">{{ $member->email ?? '—' }}</td>
                                <td class="px-4 py-3">{{ $member->phone ?? '—' }}</td>
                                <td class="px-4 py-3">@include('partials.badge', ['tone' => $member->is_active ? 'green' : 'gray', 'label' => $member->is_active ? 'Active' : 'Inactive'])</td>
                                <td class="px-4 py-3">
                                    <div class="flex justify-end gap-3">
                                        <a href="{{ route('staff.edit', $member) }}" class="font-medium text-amber-700 hover:underline">Edit</a>
                                        <form method="POST" action="{{ route('staff.destroy', $member) }}" onsubmit="return confirm('Delete {{ $member->name }}?')">@csrf @method('DELETE')
                                            <button class="font-medium text-red-700 hover:underline">Delete</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</div>
@endsection
