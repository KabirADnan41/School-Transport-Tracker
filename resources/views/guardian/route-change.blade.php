@extends('layouts.app')

@section('content')
@php
    $input = 'mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm';
    // Stops are only offered for the chosen route, in route order.
    $stopsByRoute = $routes->mapWithKeys(fn ($r) => [$r->id => $r->routeStops->map(fn ($rs) => ['id' => $rs->stop_id, 'name' => $rs->stop->name])->values()]);
@endphp
<div class="mx-auto max-w-3xl space-y-4">
    <div>
        <a href="{{ route('dashboard') }}" class="text-sm text-gray-600 hover:underline">&larr; Dashboard</a>
        <h1 class="mt-1 text-2xl font-bold">Route change</h1>
        <p class="text-sm text-gray-600">Ask for a new route or stop for your child. Nothing changes until the dispatcher approves it and the date arrives.</p>
    </div>

    @if ($children->isEmpty())
        <div class="rounded-xl bg-white p-6 text-gray-600 shadow">No enrolled child is linked to your account. Ask your provider admin to link them.</div>
    @else
        <form method="POST" action="{{ route('route-changes.store') }}" class="space-y-4 rounded-xl bg-white p-6 shadow">
            @csrf
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="student_id" class="block text-sm font-medium">Child</label>
                    <select id="student_id" name="student_id" required class="{{ $input }}" @error('student_id') aria-invalid="true" aria-describedby="student_id-error" @enderror>
                        <option value="">Choose a child</option>
                        @foreach ($children as $child)
                            <option value="{{ $child->id }}" @selected((string) old('student_id') === (string) $child->id)>{{ $child->name }}</option>
                        @endforeach
                    </select>
                    @error('student_id')<p id="student_id-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="effective_date" class="block text-sm font-medium">From date</label>
                    <input id="effective_date" name="effective_date" type="date" required min="{{ today()->addDay()->toDateString() }}" value="{{ old('effective_date') }}"
                           class="{{ $input }}" @error('effective_date') aria-invalid="true" aria-describedby="effective_date-error" @enderror>
                    @error('effective_date')<p id="effective_date-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="route_id" class="block text-sm font-medium">New route</label>
                    <select id="route_id" name="route_id" required class="{{ $input }}" @error('route_id') aria-invalid="true" aria-describedby="route_id-error" @enderror>
                        <option value="">Choose a route</option>
                        @foreach ($routes as $route)
                            <option value="{{ $route->id }}" @selected((int) old('route_id') === $route->id)>{{ $route->name }}</option>
                        @endforeach
                    </select>
                    @error('route_id')<p id="route_id-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="stop_id" class="block text-sm font-medium">New stop</label>
                    <select id="stop_id" name="stop_id" required class="{{ $input }}" @error('stop_id') aria-invalid="true" aria-describedby="stop_id-error" @enderror></select>
                    @error('stop_id')<p id="stop_id-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                </div>
            </div>
            <div class="flex justify-end">
                <button type="submit" class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">Send request</button>
            </div>
        </form>

        <script>
            (function () {
                var stopsByRoute = @json($stopsByRoute);
                var route = document.getElementById('route_id');
                var stop = document.getElementById('stop_id');
                var selected = @json(old('stop_id') ? (int) old('stop_id') : null);

                function fill() {
                    stop.innerHTML = '';
                    stop.add(new Option(route.value ? 'Choose a stop' : 'Choose a route first', ''));
                    (stopsByRoute[route.value] || []).forEach(function (s) {
                        stop.add(new Option(s.name, s.id, false, s.id === selected));
                    });
                }

                route.addEventListener('change', function () { selected = null; fill(); });
                fill();
            })();
        </script>
    @endif

    @if ($changes->isEmpty())
        <div class="rounded-xl bg-white p-6 text-gray-600 shadow">No route change requests yet.</div>
    @else
        <div class="relative overflow-x-auto rounded-xl bg-white shadow">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                    <tr>
                        <th scope="col" class="px-4 py-3">Child</th>
                        <th scope="col" class="px-4 py-3">Requested</th>
                        <th scope="col" class="px-4 py-3">From</th>
                        <th scope="col" class="px-4 py-3">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($changes as $change)
                        <tr>
                            <td class="px-4 py-3 font-medium">{{ $change->student->name }}</td>
                            <td class="px-4 py-3">{{ $change->route->name }} &middot; {{ $change->stop->name }}</td>
                            <td class="px-4 py-3">{{ $change->effective_date->format('D, j M Y') }}</td>
                            <td class="px-4 py-3">
                                {{ $change->applied_at ? 'Applied' : ucfirst($change->status) }}
                                @if ($change->blocked_reason)
                                    <span class="block text-xs text-red-700">{{ $change->blocked_reason }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
