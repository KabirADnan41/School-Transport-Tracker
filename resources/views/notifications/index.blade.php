@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-3xl space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <a href="{{ route('dashboard') }}" class="text-sm text-gray-600 hover:underline">&larr; Dashboard</a>
            <h1 class="mt-1 text-2xl font-bold">Notifications</h1>
        </div>
        @unless ($notifications->isEmpty())
            <form method="POST" action="{{ route('notifications.read-all') }}">
                @csrf
                <button type="submit" class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-medium hover:bg-gray-100">Mark all as read</button>
            </form>
        @endunless
    </div>

    @if ($notifications->isEmpty())
        <div class="rounded-xl bg-white p-6 text-gray-600 shadow">You have no notifications.</div>
    @else
        <ul class="space-y-2">
            @foreach ($notifications as $notification)
                <li class="flex flex-wrap items-start justify-between gap-3 rounded-xl p-4 shadow {{ $notification->is_read ? 'bg-white' : 'border-l-4 border-amber-500 bg-amber-50' }}">
                    <div class="min-w-0 flex-1">
                        <h2 class="break-words font-bold">
                            {{ $notification->title }}
                            @unless ($notification->is_read)
                                <span class="ml-1 rounded-full bg-gray-900 px-2 py-0.5 text-xs font-semibold text-amber-300">New</span>
                            @endunless
                        </h2>
                        <p class="text-xs text-gray-500">{{ str($notification->type)->replace('_', ' ')->ucfirst() }} · {{ $notification->created_at->format('j M Y, g:i A') }}</p>
                        <p class="mt-1 whitespace-pre-line break-words text-sm">{{ $notification->body }}</p>
                    </div>
                    @unless ($notification->is_read)
                        <form method="POST" action="{{ route('notifications.read', $notification) }}">
                            @csrf
                            <button type="submit" aria-label="Mark as read: {{ $notification->title }}"
                                    class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-medium hover:bg-gray-100">Mark as read</button>
                        </form>
                    @endunless
                </li>
            @endforeach
        </ul>

        {{ $notifications->links() }}
    @endif
</div>
@endsection
