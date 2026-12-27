@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-3xl space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <a href="{{ route('dashboard') }}" class="text-sm text-gray-600 hover:underline">&larr; Dashboard</a>
            <h1 class="mt-1 text-2xl font-bold">Notices</h1>
            <p class="text-sm text-gray-600">Announcements from your transport provider.</p>
        </div>
        @if (auth()->user()->hasRole('admin', 'dispatcher'))
            <a href="{{ route('notices.create') }}" class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">Post a notice</a>
        @endif
    </div>

    @forelse ($notices as $notice)
        <article class="rounded-xl bg-white p-4 shadow">
            <h2 class="break-words font-bold">{{ $notice->title }}</h2>
            <p class="text-xs text-gray-500">
                {{ $notice->route?->name ?? 'All routes' }} · {{ ($notice->published_at ?? $notice->created_at)->format('j M Y, g:i A') }}
            </p>
            <p class="mt-2 whitespace-pre-line break-words text-sm">{{ $notice->body }}</p>
        </article>
    @empty
        <div class="rounded-xl bg-white p-6 text-gray-600 shadow">There are no notices yet.</div>
    @endforelse

    {{ $notices->links() }}
</div>
@endsection
