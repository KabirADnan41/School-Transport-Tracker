@extends('layouts.app')

@section('content')
<div class="space-y-6">
    <div>
        <h1 class="text-2xl font-bold">Track your child's bus</h1>
        <p class="mt-1 text-gray-700">The map and expected times update by themselves every {{ config('transport.tracking.refresh_seconds') }} seconds. Expected time = scheduled time plus the bus's current delay.</p>
    </div>

    @forelse ($trips as $trip)
        <section data-live-trip data-url="{{ route('trips.live', $trip) }}" class="overflow-hidden rounded-2xl border-4 border-gray-900 bg-white shadow-lg">
            <header class="bus-body flex flex-wrap items-center justify-between gap-2 border-b-4 border-gray-900 px-5 py-3">
                <h2 class="text-lg font-extrabold">🚌 {{ $trip->route->name }} <span class="font-semibold capitalize text-gray-800">· {{ $trip->shift }}</span></h2>
                <p class="font-mono text-xs text-gray-900" data-live-updated>Loading…</p>
            </header>

            <div class="grid gap-4 p-5" data-live-children aria-live="polite" style="grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr));"></div>

            <div class="grid gap-0 lg:grid-cols-5">
                <div data-live-map class="h-80 border-y-4 border-gray-900 lg:col-span-3 lg:h-[26rem] lg:border-b-0 lg:border-r-4" role="img" aria-label="Map of the bus and its stops"></div>
                <div class="p-5 lg:col-span-2">
                    <div data-live-summary></div>
                    <h3 class="mt-5 text-sm font-semibold uppercase tracking-wide text-gray-500">Stops</h3>
                    <ol data-live-stops class="mt-1 divide-y divide-gray-100"></ol>
                </div>
            </div>
        </section>
    @empty
        <div class="rounded-2xl border-4 border-gray-900 bg-white p-8 text-center">
            <p class="text-4xl" aria-hidden="true">🅿️</p>
            <p class="mt-2 font-semibold">No bus is scheduled for your children today.</p>
            <p class="text-sm text-gray-600">Trips appear here once the day's schedule is generated.</p>
        </div>
    @endforelse
</div>

@include('partials.leaflet')
@endsection
