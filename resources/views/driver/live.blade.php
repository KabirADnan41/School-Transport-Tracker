@extends('layouts.app')

@php
    use App\Models\Trip;
    $running = $trip->status === Trip::STATUS_IN_PROGRESS;
    $reached = $trip->tripStops->whereNotNull('arrived_at')->count();
    $total = $trip->tripStops->count();
@endphp

@section('content')
<div class="mx-auto max-w-xl space-y-4">
    <a href="{{ route('trips.show', $trip) }}" class="text-sm text-gray-700 hover:underline">&larr; Trip details</a>

    <section class="overflow-hidden rounded-2xl border-4 border-gray-900 bg-white shadow-lg">
        <header class="bus-body border-b-4 border-gray-900 px-5 py-4">
            <p class="font-mono text-xs uppercase tracking-[0.25em]">Driver mode</p>
            <h1 class="text-2xl font-extrabold">{{ $trip->route->name }} <span class="capitalize">· {{ $trip->shift }}</span></h1>
            <p class="text-sm font-medium">{{ $trip->vehicle->registration_number }} · {{ $reached }} of {{ $total }} stops reached</p>
        </header>

        <div class="space-y-5 p-5">
            {{-- Location sharing status --}}
            <div id="gps-panel" class="rounded-xl border-2 border-gray-200 p-4" aria-live="polite">
                <div class="flex items-center gap-3">
                    <span id="gps-dot" class="h-3.5 w-3.5 rounded-full bg-gray-300"></span>
                    <p id="gps-status" class="font-semibold">
                        @if ($running) Starting location sharing… @else Location sharing starts when you start the trip. @endif
                    </p>
                </div>
                <p id="gps-detail" class="mt-1 text-sm text-gray-600">Your location is sent every {{ $pingSeconds }} seconds while this page is open.</p>
                @if ($running)
                    <label class="mt-3 flex items-center gap-2 text-sm text-gray-700">
                        <input type="checkbox" id="simulate" class="h-4 w-4 rounded border-gray-300 text-amber-600 focus:ring-amber-500">
                        Simulate GPS (demo without a phone: drives the bus between stops)
                    </label>
                @endif
            </div>

            {{-- Next action --}}
            @if ($trip->status === Trip::STATUS_SCHEDULED)
                <form method="POST" action="{{ route('trips.start', $trip) }}">
                    @csrf
                    <button class="w-full rounded-2xl bg-amber-500 px-6 py-6 text-2xl font-extrabold text-gray-900 shadow hover:bg-amber-400 focus:outline-none focus:ring-4 focus:ring-amber-300">
                        ▶ Start trip
                    </button>
                </form>
            @elseif ($running && $next)
                <div class="rounded-xl bg-gray-50 p-4">
                    <p class="text-sm text-gray-500">Next stop · {{ $next->stop_order }} of {{ $total }}</p>
                    <p class="text-2xl font-bold">{{ $next->stop->name }}</p>
                    <p class="text-sm text-gray-700">
                        Scheduled {{ $next->scheduledAt()?->format('g:i A') ?? '—' }}
                        @if ($delay > 0)
                            · <span class="font-semibold text-orange-700">running {{ $delay }} min late</span>
                        @endif
                    </p>
                </div>
                <form method="POST" action="{{ route('trip-stops.arrive', $next) }}">
                    @csrf
                    <button class="w-full rounded-2xl bg-green-600 px-6 py-6 text-2xl font-extrabold text-white shadow hover:bg-green-500 focus:outline-none focus:ring-4 focus:ring-green-300">
                        ✓ Arrived at {{ $next->stop->name }}
                    </button>
                </form>
            @elseif ($running)
                <p class="rounded-xl bg-green-50 p-4 font-semibold text-green-800">All stops reached.</p>
                <form method="POST" action="{{ route('trips.complete', $trip) }}">
                    @csrf
                    <button class="w-full rounded-2xl bg-gray-900 px-6 py-6 text-2xl font-extrabold text-amber-300 shadow hover:bg-gray-800">■ End trip</button>
                </form>
            @else
                <p class="rounded-xl bg-gray-50 p-4 font-semibold text-gray-700">This trip is {{ str_replace('_', ' ', $trip->status) }}.</p>
            @endif

            <ol class="divide-y divide-gray-100 text-sm">
                @foreach ($trip->tripStops as $s)
                    <li class="flex items-center justify-between gap-3 py-2">
                        <span @class(['font-bold' => $next?->is($s), 'text-gray-400' => $s->arrived_at])>{{ $s->stop_order }}. {{ $s->stop->name }}</span>
                        <span class="tabular-nums text-gray-600">{{ $s->arrived_at ? '✓ '.$s->arrived_at->format('g:i A') : $s->scheduledAt()?->format('g:i A') }}</span>
                    </li>
                @endforeach
            </ol>
        </div>
    </section>
</div>

@if ($running)
<script>
(function () {
    'use strict';

    const PING_MS = {{ $pingSeconds }} * 1000;
    const URL_ = @json(route('trips.location.store', $trip));
    const TOKEN = @json(csrf_token());
    const SIM_KEY = 'simulate-gps-trip-{{ $trip->id }}';
    // Stop coordinates in trip order, and the index of the last stop reached.
    const STOPS = @json($trip->tripStops->map(fn ($s) => [$s->stop->latitude, $s->stop->longitude])->values());
    const LAST_REACHED = {{ max(0, $reached - 1) }};
    const TICKS_PER_SEGMENT = 6; // about one minute between stops at 10 s per fix

    const dot = document.getElementById('gps-dot');
    const status = document.getElementById('gps-status');
    const detail = document.getElementById('gps-detail');
    const simulate = document.getElementById('simulate');

    let latest = null;
    let simTick = 0;

    try { simulate.checked = localStorage.getItem(SIM_KEY) === '1'; } catch (e) {}
    simulate.addEventListener('change', () => {
        try { localStorage.setItem(SIM_KEY, simulate.checked ? '1' : '0'); } catch (e) {}
        send();
    });

    function show(state, text, more) {
        dot.className = 'h-3.5 w-3.5 rounded-full ' + ({ ok: 'bg-green-500 animate-pulse', wait: 'bg-amber-400', error: 'bg-red-500' }[state]);
        status.textContent = text;
        if (more !== undefined) detail.textContent = more;
    }

    // Moves from the last stop reached towards the next one, then waits there for "Arrived".
    function simulatedFix() {
        const from = STOPS[LAST_REACHED];
        const to = STOPS[Math.min(LAST_REACHED + 1, STOPS.length - 1)];
        if (!from || !to) return null;
        simTick = Math.min(simTick + 1, TICKS_PER_SEGMENT);
        const f = simTick / TICKS_PER_SEGMENT;
        const jitter = () => (Math.random() - 0.5) * 0.0002;
        return { latitude: from[0] + (to[0] - from[0]) * f + jitter(), longitude: from[1] + (to[1] - from[1]) * f + jitter(), speed_kmh: null };
    }

    async function send() {
        const fix = simulate.checked ? simulatedFix() : latest;
        if (!fix) {
            show('wait', 'Waiting for GPS…', 'Allow location access, or tick "Simulate GPS" for a demo.');
            return;
        }
        try {
            const response = await fetch(URL_, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': TOKEN },
                body: JSON.stringify(fix),
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(data.message || `HTTP ${response.status}`);
            const speed = data.speed_kmh !== null && data.speed_kmh !== undefined ? ` · ${data.speed_kmh} km/h` : '';
            show('ok', simulate.checked ? 'Sharing simulated location' : 'Sharing live location',
                `Last sent ${data.recorded_at}${speed}. Next update in ${PING_MS / 1000} s. Keep this page open.`);
        } catch (error) {
            show('error', 'Location not sent', `${error.message}. Retrying in ${PING_MS / 1000} s.`);
        }
    }

    if ('geolocation' in navigator) {
        navigator.geolocation.watchPosition(
            (pos) => {
                latest = {
                    latitude: pos.coords.latitude,
                    longitude: pos.coords.longitude,
                    speed_kmh: pos.coords.speed !== null ? Math.max(0, pos.coords.speed * 3.6) : null,
                };
            },
            (err) => { if (!simulate.checked) show('error', 'Location unavailable', `${err.message}. Tick "Simulate GPS" to demo without a phone.`); },
            { enableHighAccuracy: true, maximumAge: 5000, timeout: 20000 },
        );
    }

    // Keep the phone's screen on while driving, where supported.
    if ('wakeLock' in navigator) {
        const lock = () => navigator.wakeLock.request('screen').catch(() => {});
        lock();
        document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') lock(); });
    }

    setTimeout(send, 1500);
    setInterval(send, PING_MS);
})();
</script>
@endif
@endsection
