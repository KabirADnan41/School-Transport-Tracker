@extends('layouts.app')

@section('content')
<div class="space-y-6">
    <div class="rounded-xl bg-white p-6 shadow">
        <p class="text-sm font-medium text-amber-600">{{ $user->roleLabel() }}</p>
        <h1 class="mt-1 text-2xl font-bold">Welcome, {{ $user->name }}</h1>
        @if ($user->provider)
            <p class="mt-1 text-gray-600">{{ $user->provider->name }}</p>
        @endif
    </div>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        @forelse ($links as [$routeName, $label, $description])
            <a href="{{ route($routeName) }}"
               class="block rounded-xl border border-gray-200 bg-white p-5 shadow-sm transition hover:border-amber-400 hover:shadow">
                <h2 class="font-semibold">{{ $label }}</h2>
                <p class="mt-1 text-sm text-gray-600">{{ $description }}</p>
            </a>
        @empty
            <p class="text-gray-600">No sections are available for your role yet.</p>
        @endforelse
    </div>
</div>
@endsection
