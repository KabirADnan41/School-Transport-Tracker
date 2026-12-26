@extends('layouts.app')

@php
    $icons = [
        'routes.index' => '🗺️', 'track.index' => '📍', 'vehicles.index' => '🚌', 'staff.index' => '🧑‍✈️', 'students.index' => '🎒',
        'guardians.index' => '👪', 'trips.index' => '🛣️', 'alerts.index' => '🚨', 'invoices.index' => '🧾',
        'dues.index' => '⏰', 'notices.index' => '📢', 'incidents.index' => '⚠️', 'route-changes.index' => '🔀',
        'absences.index' => '📅', 'notifications.index' => '🔔', 'boarding.index' => '✅', 'pickups.index' => '🤝',
    ];
@endphp

@section('content')
<div class="pb-6">
    {{-- Destination sign --}}
    <div class="mx-auto max-w-5xl">
        <div class="mx-auto w-fit rounded-t-xl border-4 border-b-0 border-gray-900 bg-gray-900 px-6 py-2 text-center font-mono">
            <p class="text-xs uppercase tracking-[0.3em] text-amber-500">Now boarding · {{ $user->roleLabel() }}</p>
            <h1 class="mt-0.5 text-lg font-bold text-amber-300 sm:text-xl">Welcome, {{ $user->name }}</h1>
        </div>

        {{-- The bus --}}
        <div class="bus-drive-in relative">
            <div class="bus-body relative rounded-[2rem] rounded-tr-[4.5rem] border-4 border-gray-900 shadow-2xl">
                <div class="flex">
                    {{-- Passenger windows = menu --}}
                    <nav class="flex-1 p-4 sm:p-6" aria-label="Dashboard sections">
                        @if ($user->provider)
                            <p class="mb-3 font-semibold text-gray-900">{{ $user->provider->name }} · pick a seat to get started</p>
                        @endif

                        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            @forelse ($links as [$routeName, $label, $description])
                                <a href="{{ route($routeName) }}"
                                   class="bus-glass group flex items-start gap-3 rounded-xl border-4 border-gray-900 p-4 transition hover:-translate-y-1 hover:shadow-lg focus:outline-none focus:ring-4 focus:ring-gray-900/40">
                                    <span class="text-3xl transition group-hover:scale-110" aria-hidden="true">{{ $icons[$routeName] ?? '🪑' }}</span>
                                    <span>
                                        <span class="block font-bold text-gray-900">{{ $label }}</span>
                                        <span class="mt-0.5 block text-sm text-gray-700">{{ $description }}</span>
                                    </span>
                                </a>
                            @empty
                                <p class="text-gray-900">No sections are available for your role yet.</p>
                            @endforelse
                        </div>
                    </nav>

                    {{-- Front: windshield, door, headlight --}}
                    <div class="hidden w-32 shrink-0 flex-col border-l-4 border-gray-900 md:flex" aria-hidden="true">
                        <div class="bus-glass m-3 flex h-28 items-end justify-center rounded-lg rounded-tr-[3.5rem] border-4 border-gray-900 pb-1 text-4xl">🧑‍✈️</div>
                        <div class="mx-3 flex flex-1 gap-1 rounded-lg border-4 border-gray-900 bg-gray-900 p-1">
                            <div class="bus-glass flex-1 rounded"></div>
                            <div class="bus-glass flex-1 rounded"></div>
                        </div>
                        <div class="flex items-center justify-end gap-2 p-3">
                            <span class="h-3 w-6 rounded-full border-2 border-gray-900 bg-orange-500"></span>
                            <span class="headlight h-7 w-7 rounded-full border-4 border-gray-900 bg-yellow-100"></span>
                        </div>
                    </div>
                </div>

                <div class="bus-stripe flex h-8 items-center px-6 font-mono text-xs font-bold uppercase tracking-[0.25em] text-amber-300">
                    {{ $user->provider->name ?? 'School Transport Tracker' }}
                </div>
                <div class="h-10"></div>
            </div>

            <div class="wheel absolute -bottom-11 left-[12%]" aria-hidden="true"></div>
            <div class="wheel absolute -bottom-11 right-[14%]" aria-hidden="true"></div>
        </div>
    </div>
</div>
<div class="road relative left-1/2 h-16 w-screen -translate-x-1/2" aria-hidden="true"></div>
@endsection
