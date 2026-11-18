@extends('layouts.app')

@php
    $statusTone = ['active' => 'green', 'suspended' => 'red', 'inactive' => 'gray'];
@endphp

@section('content')
<div class="space-y-4">
    <a href="{{ route('dashboard') }}" class="text-sm text-gray-600 hover:underline">&larr; Dashboard</a>

    <div class="flex flex-wrap items-end justify-between gap-4 rounded-xl bg-white p-6 shadow">
        <div>
            <h1 class="text-2xl font-bold">Students</h1>
            <p class="mt-1 text-gray-600">Enrolment, route and stop allocation.</p>
        </div>
        <div class="flex flex-wrap items-end gap-2">
            <form method="GET" action="{{ route('students.index') }}" class="flex flex-wrap items-end gap-2">
                <input type="search" name="q" value="{{ $search }}" placeholder="Search by name" class="rounded-lg border border-gray-300 px-3 py-2 text-sm" aria-label="Search students">
                <select name="route_id" class="rounded-lg border border-gray-300 px-3 py-2 text-sm" aria-label="Filter by route">
                    <option value="">All routes</option>
                    @foreach ($routes as $route)
                        <option value="{{ $route->id }}" @selected($routeId === $route->id)>{{ $route->name }}</option>
                    @endforeach
                </select>
                <button class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium hover:bg-gray-100">Filter</button>
            </form>
            <a href="{{ route('students.create') }}" class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">Enrol student</a>
        </div>
    </div>

    @if ($students->isEmpty())
        <div class="rounded-xl border border-dashed border-gray-300 bg-white p-10 text-center text-gray-600">No students found.</div>
    @else
        <div class="overflow-x-auto rounded-xl bg-white shadow">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                    <tr>
                        <th class="px-4 py-3">Name</th>
                        <th class="px-4 py-3">Grade</th>
                        <th class="px-4 py-3">Route</th>
                        <th class="px-4 py-3">Stop</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($students as $student)
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-3 font-medium">{{ $student->name }}</td>
                            <td class="px-4 py-3">{{ $student->grade ?? '—' }}</td>
                            <td class="px-4 py-3">{{ $student->route?->name ?? '—' }}</td>
                            <td class="px-4 py-3">{{ $student->stop?->name ?? '—' }}</td>
                            <td class="px-4 py-3">@include('partials.badge', ['tone' => $statusTone[$student->status] ?? 'gray', 'label' => ucfirst($student->status)])</td>
                            <td class="px-4 py-3">
                                <div class="flex justify-end gap-3">
                                    <a href="{{ route('students.edit', $student) }}" class="font-medium text-amber-700 hover:underline">Edit</a>
                                    <form method="POST" action="{{ route('students.destroy', $student) }}" onsubmit="return confirm('Delete {{ $student->name }}?')">@csrf @method('DELETE')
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
</div>
@endsection
