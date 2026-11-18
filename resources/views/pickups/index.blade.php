@extends('layouts.app')

@use('App\Models\AuthorizedPickup')

@section('content')
@php
    $tones = [
        'pending' => 'bg-amber-100 text-amber-800',
        'approved' => 'bg-green-100 text-green-800',
        'rejected' => 'bg-red-100 text-red-800',
    ];
@endphp
<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <a href="{{ route('dashboard') }}" class="text-sm text-gray-600 hover:underline">&larr; Dashboard</a>
            <h1 class="mt-1 text-2xl font-bold">Authorised pickups</h1>
            <p class="text-sm text-gray-600">
                @if ($isAdmin)
                    People guardians have nominated to collect their children. Check the details and photo, then approve or reject.
                @else
                    People you have nominated to collect your child. Each must be approved by your provider admin.
                @endif
            </p>
        </div>
        @unless ($isAdmin)
            <a href="{{ route('pickups.create') }}" class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">Add a person</a>
        @endunless
    </div>

    @if ($isAdmin)
        <nav class="flex flex-wrap gap-2 text-sm" aria-label="Filter by status">
            <a href="{{ route('pickups.index') }}" @class(['rounded-full px-3 py-1', 'bg-gray-900 text-white' => ! $filter, 'bg-gray-200' => $filter]) @if (! $filter) aria-current="page" @endif>All</a>
            @foreach (AuthorizedPickup::STATUSES as $status)
                <a href="{{ route('pickups.index', ['status' => $status]) }}"
                   @class(['rounded-full px-3 py-1', 'bg-gray-900 text-white' => $filter === $status, 'bg-gray-200' => $filter !== $status])
                   @if ($filter === $status) aria-current="page" @endif>{{ ucfirst($status) }}</a>
            @endforeach
        </nav>
    @endif

    @forelse ($pickups as $pickup)
        <div class="flex flex-wrap items-center gap-4 rounded-xl bg-white p-4 shadow">
            @if ($pickup->photo_path)
                <img src="{{ route('pickups.photo', $pickup) }}" alt="Photo of {{ $pickup->name }}" class="h-16 w-16 rounded-full object-cover">
            @endif
            <div class="min-w-0 flex-1">
                <p class="font-semibold">{{ $pickup->name }} <span class="font-normal text-gray-600">· {{ $pickup->relation }}</span></p>
                <p class="text-sm text-gray-600">Phone {{ $pickup->phone }} · for {{ $pickup->student->name }}</p>
                @if ($isAdmin)
                    <p class="text-xs text-gray-500">Nominated by {{ $pickup->guardian->user->name }}</p>
                @endif
            </div>
            <span class="rounded-full px-3 py-1 text-xs font-semibold {{ $tones[$pickup->approval_status] ?? 'bg-gray-100' }}">{{ ucfirst($pickup->approval_status) }}</span>

            <div class="flex gap-2">
                @if ($isAdmin)
                    @if ($pickup->canTransitionTo(AuthorizedPickup::STATUS_APPROVED))
                        <form method="POST" action="{{ route('pickups.approve', $pickup) }}">@csrf
                            <button type="submit" aria-label="Approve {{ $pickup->name }}" class="rounded-lg bg-green-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-green-800">Approve</button>
                        </form>
                    @endif
                    @if ($pickup->canTransitionTo(AuthorizedPickup::STATUS_REJECTED))
                        <form method="POST" action="{{ route('pickups.reject', $pickup) }}">@csrf
                            <button type="submit" aria-label="Reject {{ $pickup->name }}" class="rounded-lg bg-red-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-red-700">Reject</button>
                        </form>
                    @endif
                @else
                    <form method="POST" action="{{ route('pickups.destroy', $pickup) }}" onsubmit="return confirm('Remove this person?')">@csrf @method('DELETE')
                        <button type="submit" aria-label="Remove {{ $pickup->name }}" class="rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium hover:bg-gray-100">Remove</button>
                    </form>
                @endif
            </div>
        </div>
    @empty
        <div class="rounded-xl bg-white p-6 text-gray-600 shadow">
            @if ($isAdmin)
                No pickup nominations{{ $filter ? " with status \"{$filter}\"" : '' }}.
            @else
                You have not added anyone yet.
            @endif
        </div>
    @endforelse
</div>
@endsection
