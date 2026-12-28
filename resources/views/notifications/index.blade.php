@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-3xl space-y-4">
    <div>
        <a href="{{ route('dashboard') }}" class="text-sm text-gray-600 hover:underline">&larr; Dashboard</a>
        <h1 class="mt-1 text-2xl font-bold">Notifications</h1>
    </div>

    @if ($notifications->isEmpty())
        <div class="rounded-xl bg-white p-6 text-gray-600 shadow">You have no notifications.</div>
    @else
        <ul class="space-y-2">
            @foreach ($notifications as $notification)
                <li class="rounded-xl bg-white p-4 shadow">
                    <h2 class="break-words font-bold">{{ $notification->title }}</h2>
                    <p class="text-xs text-gray-500">{{ str($notification->type)->replace('_', ' ')->ucfirst() }} · {{ $notification->created_at->format('j M Y, g:i A') }}</p>
                    <p class="mt-1 whitespace-pre-line break-words text-sm">{{ $notification->body }}</p>
                </li>
            @endforeach
        </ul>

        {{ $notifications->links() }}
    @endif
</div>
@endsection
