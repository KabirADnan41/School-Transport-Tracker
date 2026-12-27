@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-5xl space-y-4">
    <div>
        <a href="{{ route('dashboard') }}" class="text-sm text-gray-600 hover:underline">&larr; Dashboard</a>
        <h1 class="mt-1 text-2xl font-bold">Route change requests</h1>
        <p class="text-sm text-gray-600">Approving reserves the seat; the student moves on the effective date.</p>
    </div>

    @foreach (['Waiting' => $open, 'Recently closed' => $closed] as $heading => $changes)
        <h2 class="text-lg font-semibold">{{ $heading }}</h2>

        @if ($changes->isEmpty())
            <div class="rounded-xl bg-white p-6 text-gray-600 shadow">{{ $heading === 'Waiting' ? 'No requests are waiting.' : 'No closed requests yet.' }}</div>
        @else
            <div class="relative overflow-x-auto rounded-xl bg-white shadow">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                        <tr>
                            <th scope="col" class="px-4 py-3">Student</th>
                            <th scope="col" class="px-4 py-3">Now</th>
                            <th scope="col" class="px-4 py-3">Requested</th>
                            <th scope="col" class="px-4 py-3">From</th>
                            <th scope="col" class="px-4 py-3">Status</th>
                            <th scope="col" class="px-4 py-3"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($changes as $change)
                            <tr>
                                <td class="px-4 py-3 font-medium">{{ $change->student->name }}</td>
                                <td class="px-4 py-3">{{ $change->student->route ? $change->student->route->name.' · '.$change->student->stop?->name : 'Not assigned' }}</td>
                                <td class="px-4 py-3">{{ $change->route->name }} &middot; {{ $change->stop->name }}</td>
                                <td class="px-4 py-3">{{ $change->effective_date->format('D, j M Y') }}</td>
                                <td class="px-4 py-3">
                                    {{ $change->applied_at ? 'Applied' : ucfirst($change->status) }}
                                    @if ($change->blocked_reason)
                                        <span class="block text-xs text-red-700">{{ $change->blocked_reason }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3">
                                    @if ($change->isOpen())
                                        <div class="flex justify-end gap-2">
                                            @if ($change->status === \App\Models\RouteChangeRequest::STATUS_PENDING)
                                                <form method="POST" action="{{ route('route-changes.approve', $change) }}" onsubmit="return confirm('Approve this route change?')">
                                                    @csrf
                                                    <button type="submit" aria-label="Approve the request for {{ $change->student->name }}"
                                                            class="rounded-lg bg-green-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-green-800">Approve</button>
                                                </form>
                                            @endif
                                            <form method="POST" action="{{ route('route-changes.reject', $change) }}" onsubmit="return confirm('Reject this route change?')">
                                                @csrf
                                                <button type="submit" aria-label="Reject the request for {{ $change->student->name }}"
                                                        class="rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium hover:bg-gray-100">Reject</button>
                                            </form>
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endforeach
</div>
@endsection
