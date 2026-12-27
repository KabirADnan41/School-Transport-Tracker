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
                    <p id="gps-status" class="font-semibold">Checking location access…</p>
                </div>
                <p id="gps-detail" class="mt-1 text-sm text-gray-600">
                    @if ($running) Your location is sent every {{ $pingSeconds }} seconds while this page is open.
                    @else Your location is shown on the map now and is shared with guardians once you start the trip. @endif
                </p>

                {{-- Shown until the browser has been given location access --}}
                <div id="gps-permission" class="mt-3 hidden rounded-lg bg-amber-50 p-3">
                    <button type="button" id="gps-allow"
                            class="w-full rounded-lg bg-amber-500 px-4 py-3 text-base font-extrabold text-gray-900 shadow hover:bg-amber-400 focus:outline-none focus:ring-4 focus:ring-amber-300">
                        📍 Allow location access
                    </button>
                    <p id="gps-permission-help" class="mt-2 text-xs text-gray-700">Driver mode needs your location so guardians and dispatch can see the bus. Click the button, then choose <strong>Allow</strong> in the browser's pop-up.</p>
                </div>
                @if ($running)
                    <label class="mt-3 flex items-center gap-2 text-sm text-gray-700">
                        <input type="checkbox" id="simulate" class="h-4 w-4 rounded border-gray-300 text-amber-600 focus:ring-amber-500">
                        Simulate GPS (demo without a phone: drives the bus between stops)
                    </label>
                @endif
            </div>

            @if ($running || $trip->status === Trip::STATUS_SCHEDULED)
                <div>
                    <div id="driver-map" class="h-72 overflow-hidden rounded-xl border-4 border-gray-900" role="img" aria-label="Map showing your current location and the stops"></div>
                    <div class="mt-2 flex items-center justify-between gap-2 text-xs text-gray-600">
                        <span id="gps-coords">Your location will appear on the map.</span>
                        <button type="button" id="recenter" class="rounded-lg border border-gray-300 bg-white px-2.5 py-1 font-semibold text-gray-800 hover:bg-gray-100">Centre on me</button>
                    </div>
                </div>
            @endif

            {{-- Next action --}}
            @if ($trip->status === Trip::STATUS_SCHEDULED)
                <form method="POST" action="{{ route('trips.start', $trip) }}" id="start-trip-form">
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
                        · expected <strong>{{ $expected[$next->id]?->format('g:i A') ?? '—' }}</strong>
                        @if ($delay > 0)
                            · <span class="font-semibold text-orange-700">running {{ $delay }} min late</span>
                        @elseif ($delay < 0)
                            · <span class="font-semibold text-green-700">{{ abs($delay) }} min early</span>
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
                    @php
                        $scheduledText = $s->scheduledAt()?->format('g:i A');
                        $expectedText = $expected[$s->id]?->format('g:i A');
                    @endphp
                    <li class="py-2">
                        <div class="flex items-center justify-between gap-3">
                            <span @class(['font-bold' => $next?->is($s), 'text-gray-400' => $s->arrived_at])>{{ $s->stop_order }}. {{ $s->stop->name }}</span>
                            <span class="text-right tabular-nums text-gray-600">
                                @if ($s->arrived_at)
                                    ✓ {{ $s->arrived_at->format('g:i A') }}
                                @elseif ($expectedText && $expectedText !== $scheduledText)
                                    <span class="text-gray-400 line-through">{{ $scheduledText }}</span>
                                    <span class="font-semibold text-gray-900">expected {{ $expectedText }}</span>
                                @else
                                    {{ $scheduledText }}
                                @endif
                            </span>
                        </div>
                        @if ($s->arrived_at && $running)
                            <details class="mt-1 text-xs">
                                <summary class="cursor-pointer text-gray-500 hover:text-gray-800">Wrong time? Change it</summary>
                                <form method="POST" action="{{ route('trip-stops.arrival.update', $s) }}" class="mt-2 flex items-center gap-2">
                                    @csrf
                                    @method('PATCH')
                                    <label class="sr-only" for="arrived-{{ $s->id }}">Arrival time at {{ $s->stop->name }}</label>
                                    <input id="arrived-{{ $s->id }}" type="time" name="arrived_time" value="{{ $s->arrived_at->format('H:i') }}" required
                                           class="rounded-lg border border-gray-300 px-2 py-1 text-sm">
                                    <button class="rounded-lg bg-gray-900 px-3 py-1.5 font-semibold text-white hover:bg-gray-700">Save</button>
                                </form>
                            </details>
                        @endif
                    </li>
                @endforeach
            </ol>
        </div>
    </section>
</div>

@if ($running || $trip->status === Trip::STATUS_SCHEDULED)
@include('partials.leaflet')
<script>
// Runs after the deferred live-trip.js, which provides the bus marker icon.
document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    const RUNNING = @json($running); // location is only sent while the trip is running
    const PING_MS = {{ $pingSeconds }} * 1000;
    const URL_ = @json(route('trips.location.store', $trip));
    const TOKEN = @json(csrf_token());
    const SIM_KEY = 'simulate-gps-trip-{{ $trip->id }}';
    // Stop coordinates in trip order, and the index of the last stop reached.
    const ROAD_LEGS = @json($roadLegs); // road path per leg between stops, or null
    const STOPS = @json($trip->tripStops->map(fn ($s) => [$s->stop->latitude, $s->stop->longitude])->values());
    const STOP_NAMES = @json($trip->tripStops->map(fn ($s) => e($s->stop_order.'. '.$s->stop->name))->values()); // Leaflet tooltips render HTML
    const REACHED = {{ $reached }};
    const LAST_REACHED = {{ max(0, $reached - 1) }};
    const TICKS_PER_SEGMENT = 6; // about one minute between stops at 10 s per fix

    const dot = document.getElementById('gps-dot');
    const status = document.getElementById('gps-status');
    const detail = document.getElementById('gps-detail');
    const simulate = document.getElementById('simulate');

    let latest = null;
    let latestAccuracy = null;
    let simTick = 0;
    let sentFirst = false;

    // Map: the stops, plus "you are here" from the browser's location.
    const coordsEl = document.getElementById('gps-coords');
    let map = null, me = null, accuracyCircle = null, centred = false;

    if (typeof L !== 'undefined') {
        map = L.map('driver-map');
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(map);
        const pts = STOPS.filter((p) => p[0] !== null && p[1] !== null);
        if (pts.length) {
            L.polyline(ROAD_LEGS ? ROAD_LEGS.flat() : pts, { color: '#2563eb', weight: 5, opacity: 0.55 }).addTo(map);
            map.fitBounds(pts, { padding: [25, 25] });
        } else {
            map.setView([23.78, 90.39], 12);
        }
        STOPS.forEach((p, i) => {
            if (p[0] === null) return;
            const reached = i < REACHED, next = i === REACHED;
            L.circleMarker(p, { radius: 7, weight: 2, color: reached ? '#15803d' : next ? '#b45309' : '#4b5563', fillColor: reached ? '#22c55e' : next ? '#f59e0b' : '#d1d5db', fillOpacity: 1 })
                .bindTooltip(STOP_NAMES[i]).addTo(map);
        });
    }

    function showOnMap(lat, lng, accuracy) {
        if (coordsEl) coordsEl.textContent = `You: ${lat.toFixed(5)}, ${lng.toFixed(5)}` + (accuracy ? ` (±${Math.round(accuracy)} m)` : '');
        if (!map) return;
        const pos = [lat, lng];
        if (!me) {
            me = L.marker(pos, { zIndexOffset: 1000, icon: window.busMarkerIcon(true) })
                .bindTooltip('You are here').addTo(map);
        } else {
            me.setLatLng(pos);
        }
        if (accuracy) {
            accuracyCircle ? accuracyCircle.setLatLng(pos).setRadius(accuracy)
                : (accuracyCircle = L.circle(pos, { radius: accuracy, color: '#2563eb', weight: 1, fillOpacity: 0.12 }).addTo(map));
        }
        if (!centred) {
            map.setView(pos, 16);
            centred = true;
        } else if (!map.getBounds().pad(-0.2).contains(pos)) {
            // Follow the bus before it reaches the edge of the map.
            map.panTo(pos);
        }
    }

    document.getElementById('recenter').addEventListener('click', () => {
        const target = me ? me.getLatLng() : null;
        if (target && map) map.setView(target, 16);
    });

    // Real GPS by default: the demo simulation never switches itself on (an
    // older version remembered the tick box, so clear that).
    try { localStorage.removeItem(SIM_KEY); } catch (e) {}
    if (simulate) {
        simulate.checked = false;
        simulate.addEventListener('change', () => {
            simTick = 0;
            if (!simulate.checked && latest) showOnMap(latest.latitude, latest.longitude, latestAccuracy);
            send();
        });
    }
    const simulating = () => Boolean(simulate && simulate.checked);

    // Distance in metres between two points.
    function metres(lat1, lng1, lat2, lng2) {
        const r = Math.PI / 180;
        const a = Math.sin((lat2 - lat1) * r / 2) ** 2
            + Math.cos(lat1 * r) * Math.cos(lat2 * r) * Math.sin((lng2 - lng1) * r / 2) ** 2;
        return 6371000 * 2 * Math.asin(Math.min(1, Math.sqrt(a)));
    }

    // Laptops and phones report a slightly different spot every few seconds
    // even when standing still. Only treat it as a move when the new fix is
    // further away than that noise (half the reported accuracy, 10 to 50 m).
    function hasMoved(lat, lng, accuracy) {
        if (!latest) return true;
        const noise = Math.min(50, Math.max(10, (accuracy || 20) / 2));
        return metres(latest.latitude, latest.longitude, lat, lng) >= noise;
    }

    function show(state, text, more) {
        dot.className = 'h-3.5 w-3.5 rounded-full ' + ({ ok: 'bg-green-500 animate-pulse', wait: 'bg-amber-400', error: 'bg-red-500' }[state]);
        status.textContent = text;
        if (more !== undefined) detail.textContent = more;
    }

    // The point a fraction f (0-1) of the way along a path, measured by distance.
    function pointAlong(path, f) {
        const lens = [];
        let total = 0;
        for (let i = 1; i < path.length; i++) {
            const d = metres(path[i - 1][0], path[i - 1][1], path[i][0], path[i][1]);
            lens.push(d);
            total += d;
        }
        let want = total * f;
        for (let i = 0; i < lens.length; i++) {
            if (want <= lens[i] || i === lens.length - 1) {
                const t = lens[i] ? Math.min(1, want / lens[i]) : 0;
                return [path[i][0] + (path[i + 1][0] - path[i][0]) * t, path[i][1] + (path[i + 1][1] - path[i][1]) * t];
            }
            want -= lens[i];
        }
        return path[path.length - 1];
    }

    // Moves from the last stop reached towards the next one, then waits there for "Arrived".
    function simulatedFix() {
        const from = STOPS[LAST_REACHED];
        const to = STOPS[Math.min(LAST_REACHED + 1, STOPS.length - 1)];
        if (!from || !to) return null;
        simTick = Math.min(simTick + 1, TICKS_PER_SEGMENT);
        const f = simTick / TICKS_PER_SEGMENT;
        // Drive along the road between the two stops (a straight line only if there is no road path).
        const road = ROAD_LEGS && ROAD_LEGS[LAST_REACHED] && ROAD_LEGS[LAST_REACHED].length > 1 ? ROAD_LEGS[LAST_REACHED] : [from, to];
        const p = pointAlong(road, f);
        return { latitude: p[0], longitude: p[1], speed_kmh: null };
    }

    async function send() {
        const fix = simulating() ? simulatedFix() : latest;
        if (!fix) {
            if (!window.isSecureContext) {
                show('error', 'Location needs a secure page', 'Browsers only share GPS on https:// or on http://127.0.0.1 / localhost. Open the site that way, or tick "Simulate GPS".');
            } else {
                show('wait', 'Waiting for GPS…', 'Allow location access when the browser asks, or tick "Simulate GPS" for a demo.');
            }
            return;
        }
        if (simulating()) showOnMap(fix.latitude, fix.longitude);
        if (!RUNNING) {
            show('ok', 'Location found', 'Start the trip to share it with guardians and dispatch.');
            return;
        }
        sentFirst = true;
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
            show('ok', simulating() ? 'Sharing simulated location' : 'Sharing live location',
                `Last sent ${data.recorded_at}${speed}. Next update in ${PING_MS / 1000} s. Keep this page open.`);
        } catch (error) {
            show('error', 'Location not sent', `${error.message}. Retrying in ${PING_MS / 1000} s.`);
        }
    }

    // ---- Location access -------------------------------------------------
    const permissionBox = document.getElementById('gps-permission');
    const permissionHelp = document.getElementById('gps-permission-help');
    const allowButton = document.getElementById('gps-allow');
    let watchId = null;

    const HELP = {
        1: 'Location access is blocked for this site. Click the icon at the left of the address bar → Site permissions → Location → Allow, then reload this page.',
        2: 'Your device could not find its position. On Windows turn on Settings → Privacy & security → Location (and "Let apps access your location"), or use a phone.',
        3: 'Finding your position is taking too long. Move near a window and press the button again.',
    };

    function askForAccess(message) {
        permissionBox.classList.remove('hidden');
        if (message) permissionHelp.textContent = message;
    }

    function accessGiven() {
        permissionBox.classList.add('hidden');
    }

    function onFix(pos) {
        accessGiven();
        const { latitude, longitude, accuracy, speed } = pos.coords;

        if (!hasMoved(latitude, longitude, accuracy)) {
            // Same place: the bus stays put and keeps reporting this position.
            latest.speed_kmh = 0;
            return;
        }

        latest = { latitude, longitude, speed_kmh: speed !== null ? Math.max(0, speed * 3.6) : null };
        latestAccuracy = accuracy;
        if (!simulating()) {
            showOnMap(latitude, longitude, accuracy);
            // Send the very first fix straight away instead of waiting for the next tick.
            if (!sentFirst) send();
        }
    }

    function onError(err) {
        if (simulating()) return;
        askForAccess(HELP[err.code] || err.message);
        show('error', err.code === 1 ? 'Location access needed' : 'Location unavailable',
            RUNNING ? 'See the steps below, or tick "Simulate GPS" for a demo.' : 'See the steps below. Guardians can only see the bus once your location is shared.');
    }

    // Asking for the position is what makes the browser show its "Allow location?" pop-up.
    function startWatching() {
        if (!('geolocation' in navigator)) {
            show('error', 'This browser cannot share location', 'Use Chrome, Edge or Safari.');
            return;
        }
        if (!window.isSecureContext) {
            askForAccess('Browsers only share location on https:// or on http://127.0.0.1. Open the site at http://127.0.0.1:8000.');
            show('error', 'Location needs a secure page', 'Open the site at http://127.0.0.1:8000 (or over https) to share your location.');
            return;
        }
        if (watchId !== null) navigator.geolocation.clearWatch(watchId);
        show('wait', 'Waiting for location access…', 'Choose "Allow" when the browser asks for your location.');
        watchId = navigator.geolocation.watchPosition(onFix, onError, { enableHighAccuracy: true, maximumAge: 5000, timeout: 20000 });
    }

    allowButton.addEventListener('click', startWatching);

    // Show the button until access is given, and react if the driver changes it.
    if (navigator.permissions && navigator.permissions.query) {
        navigator.permissions.query({ name: 'geolocation' }).then((perm) => {
            const update = () => {
                if (perm.state === 'granted') accessGiven();
                else if (perm.state === 'denied') askForAccess(HELP[1]);
                else askForAccess();
            };
            update();
            perm.onchange = () => {
                update();
                if (perm.state === 'granted') startWatching();
            };
        }).catch(() => askForAccess());
    } else {
        askForAccess();
    }

    // Ask straight away when driver mode opens.
    startWatching();

    // "Start trip" makes sure location access was asked for before starting.
    const startForm = document.getElementById('start-trip-form');
    if (startForm) {
        startForm.addEventListener('submit', (event) => {
            if (latest || !('geolocation' in navigator)) return;
            event.preventDefault();
            const go = () => startForm.submit();
            navigator.geolocation.getCurrentPosition(go, go, { enableHighAccuracy: true, timeout: 15000 });
        });
    }

    // Keep the phone's screen on while driving, where supported.
    if ('wakeLock' in navigator) {
        const lock = () => navigator.wakeLock.request('screen').catch(() => {});
        lock();
        document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') lock(); });
    }

    if (RUNNING) {
        setTimeout(send, 1500);
        setInterval(send, PING_MS);
    }
});
</script>
@endif
@endsection
