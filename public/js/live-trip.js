/*
 * Live trip panel (F8 + F9). Polls the trip's live feed and updates:
 *   [data-live-map]        Leaflet map with stops, the bus and its trail
 *   [data-live-summary]    current stop, next stop, delay, last GPS fix
 *   [data-live-children]   a guardian's children: stops away and expected time
 *   [data-live-stops]      ordered stop list with expected times
 *   [data-expected-for=ID] any element showing one stop's expected time
 *
 * Usage: <section data-live-trip data-url="/trips/1/live"> ... </section>
 */
(function () {
    'use strict';

    const STATE_STYLE = {
        reached: { color: '#15803d', fill: '#22c55e', label: 'Reached' },
        next: { color: '#b45309', fill: '#f59e0b', label: 'Next stop' },
        upcoming: { color: '#4b5563', fill: '#d1d5db', label: 'Upcoming' },
    };

    const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    }[c]));

    const plural = (n, word) => `${n} ${word}${n === 1 ? '' : 's'}`;

    /*
     * The bus logo used as the live-location marker. It is a fixed 40x40 box
     * anchored at its exact centre, so the logo sits right on the GPS point.
     * A pulsing ring shows the position is live.
     */
    if (!document.getElementById('bus-marker-style')) {
        const style = document.createElement('style');
        style.id = 'bus-marker-style';
        style.textContent = `
            .bus-marker { position: relative; width: 40px; height: 40px; }
            .bus-marker__badge { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center;
                border-radius: 9999px; background: #f59e0b; border: 3px solid #111827; box-shadow: 0 3px 8px rgba(0,0,0,.35); }
            .bus-marker__badge svg { width: 22px; height: 22px; }
            .bus-marker--live::before { content: ""; position: absolute; inset: -6px; border-radius: 9999px;
                border: 3px solid #f59e0b; animation: bus-marker-pulse 1.8s ease-out infinite; }
            .bus-marker--stale .bus-marker__badge { background: #9ca3af; }
            @keyframes bus-marker-pulse { from { transform: scale(.8); opacity: .9; } to { transform: scale(1.6); opacity: 0; } }
            @media (prefers-reduced-motion: reduce) { .bus-marker--live::before { animation: none; } }`;
        document.head.appendChild(style);
    }

    window.busMarkerIcon = function (live) {
        return L.divIcon({
            className: '',
            iconSize: [40, 40],
            iconAnchor: [20, 20],
            tooltipAnchor: [0, -22],
            html: `<div class="bus-marker ${live ? 'bus-marker--live' : 'bus-marker--stale'}"><div class="bus-marker__badge">
                <svg viewBox="0 0 24 24" fill="none" stroke="#111827" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M8 6v6"/><path d="M15 6v6"/><path d="M2 12h19.6"/>
                    <path d="M18 18h3s.5-1.7.8-2.8c.1-.4.2-.8.2-1.2 0-.4-.1-.8-.2-1.2l-1.4-5C20.1 6.8 19.1 6 18 6H4a2 2 0 0 0-2 2v10h3"/>
                    <circle cx="7" cy="18" r="2"/><path d="M9 18h5"/><circle cx="16" cy="18" r="2"/>
                </svg></div></div>`,
        });
    };

    function stopsAwayText(child) {
        if (child.reached) return 'The bus has reached this stop';
        if (child.stops_away === null) return 'Stop not on this trip';
        if (child.stops_away === 1) return 'Next stop: the bus is on its way';
        return `${plural(child.stops_away, 'stop')} away`;
    }

    function initPanel(panel) {
        const url = panel.dataset.url;
        const mapEl = panel.querySelector('[data-live-map]');
        const summaryEl = panel.querySelector('[data-live-summary]');
        const childrenEl = panel.querySelector('[data-live-children]');
        const stopsEl = panel.querySelector('[data-live-stops]');
        const updatedEl = panel.querySelector('[data-live-updated]');

        let map = null;
        let busMarker = null;
        let trailLine = null;
        let stopMarkers = {};
        let fitted = false;
        let timer = null;
        let refreshMs = 10000;

        function ensureMap(data) {
            if (!mapEl || map || typeof L === 'undefined') return;

            map = L.map(mapEl, { scrollWheelZoom: false });
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                attribution: '&copy; OpenStreetMap contributors',
            }).addTo(map);

            const coords = data.stops.filter((s) => s.lat !== null && s.lng !== null).map((s) => [s.lat, s.lng]);
            if (coords.length) {
                // The planned route follows the roads (the server routes it); straight lines only as a fallback.
                L.polyline(data.path && data.path.length ? data.path : coords, { color: '#2563eb', weight: 5, opacity: 0.55 }).addTo(map);
                map.fitBounds(coords, { padding: [30, 30] });
            } else {
                map.setView([23.78, 90.39], 12);
            }

            trailLine = L.polyline([], { color: '#f59e0b', weight: 5, opacity: 0.9 }).addTo(map);
        }

        function drawMap(data) {
            ensureMap(data);
            if (!map) return;

            const mine = new Set(data.children.map((c) => c.stop_id).filter(Boolean));

            data.stops.forEach((stop) => {
                if (stop.lat === null || stop.lng === null) return;
                const style = STATE_STYLE[stop.state];
                const isMine = mine.has(stop.id);
                const options = {
                    radius: isMine ? 11 : 8,
                    color: isMine ? '#1d4ed8' : style.color,
                    weight: isMine ? 4 : 2,
                    fillColor: style.fill,
                    fillOpacity: 1,
                };
                const tip = `<strong>${esc(stop.order)}. ${esc(stop.name)}</strong>${isMine ? ' (your stop)' : ''}<br>`
                    + (stop.arrived ? `Reached ${esc(stop.arrived)}` : `Expected ${esc(stop.expected ?? stop.scheduled ?? '—')}`);

                if (stopMarkers[stop.id]) {
                    stopMarkers[stop.id].setStyle(options).setTooltipContent(tip);
                } else {
                    stopMarkers[stop.id] = L.circleMarker([stop.lat, stop.lng], options).bindTooltip(tip).addTo(map);
                }
            });

            trailLine.setLatLngs(data.trail);

            if (data.location) {
                const pos = [data.location.lat, data.location.lng];
                const icon = window.busMarkerIcon(data.location.live);
                if (busMarker) {
                    busMarker.setLatLng(pos).setIcon(icon);
                } else {
                    busMarker = L.marker(pos, { icon, zIndexOffset: 1000 }).addTo(map);
                }
                busMarker.bindTooltip(data.location.live ? 'Bus (live)' : `Bus · last seen ${esc(data.location.recorded_at)}`);

                if (!fitted || !map.getBounds().pad(-0.2).contains(pos)) {
                    map.panTo(pos);
                    fitted = true;
                }
            }
        }

        function drawSummary(data) {
            if (!summaryEl) return;
            const t = data.trip;
            const statusText = {
                scheduled: 'Not started yet',
                in_progress: 'On the road',
                completed: 'Trip finished',
                cancelled: 'Trip cancelled',
            }[t.status] ?? t.status;

            const delay = data.delay_minutes;
            const delayBadge = t.status === 'completed' || t.status === 'cancelled'
                ? ''
                : delay > 0
                    ? `<span class="rounded-full bg-orange-100 px-2.5 py-0.5 text-xs font-semibold text-orange-800">Running ${delay} min late</span>`
                    : delay < 0
                        ? `<span class="rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-semibold text-green-800">Running ${-delay} min early</span>`
                        : '<span class="rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-semibold text-green-800">On time</span>';

            let gps = t.status === 'in_progress'
                ? '<span class="text-gray-500">No location yet: the bus appears once the driver opens driver mode on their phone</span>'
                : '<span class="text-gray-500">The bus appears on the map once the trip starts</span>';
            if (data.location) {
                const speed = data.location.speed_kmh !== null ? ` · ${data.location.speed_kmh} km/h` : '';
                gps = data.location.live
                    ? `<span class="inline-flex items-center gap-1.5 text-green-700"><span class="h-2 w-2 animate-pulse rounded-full bg-green-500"></span>Live · ${esc(data.location.recorded_at)}${speed}</span>`
                    : `<span class="text-gray-600">Last seen ${esc(data.location.recorded_at)}</span>`;
            }

            summaryEl.innerHTML = `
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-semibold">${esc(statusText)}</span>${delayBadge}
                    <span class="text-sm">${gps}</span>
                </div>
                <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-3">
                    <div><dt class="text-gray-500">Current stop</dt><dd class="font-medium">${data.current_stop ? `${esc(data.current_stop.name)} <span class="text-gray-500">(${esc(data.current_stop.arrived)})</span>` : '—'}</dd></div>
                    <div><dt class="text-gray-500">Next stop</dt><dd class="font-medium">${data.next_stop ? `${esc(data.next_stop.name)} <span class="text-gray-500">· expected ${esc(data.next_stop.expected ?? '—')}</span>` : '—'}</dd></div>
                    <div><dt class="text-gray-500">Progress</dt><dd class="font-medium">${data.stops_reached} of ${data.stops_total} stops reached</dd></div>
                </dl>`;
        }

        function drawChildren(data) {
            if (!childrenEl) return;
            if (!data.children.length) {
                childrenEl.innerHTML = '';
                return;
            }
            childrenEl.innerHTML = data.children.map((c) => `
                <div class="rounded-xl border-4 border-gray-900 bg-amber-50 p-4">
                    <p class="font-bold">${esc(c.name)}${c.suspended ? ' <span class="ml-1 rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-800">Service suspended</span>' : ''}</p>
                    <p class="text-sm text-gray-600">${esc(c.stop ?? 'No stop assigned')}</p>
                    <p class="mt-2 text-2xl font-extrabold tabular-nums">${c.reached ? '✓' : (c.stops_away ?? '—')}<span class="ml-1 text-sm font-semibold text-gray-700">${esc(stopsAwayText(c))}</span></p>
                    <p class="text-sm">${c.reached ? 'Reached' : 'Expected'} <strong class="tabular-nums">${esc(c.expected ?? '—')}</strong></p>
                </div>`).join('');
        }

        function drawStops(data) {
            data.stops.forEach((s) => {
                panel.ownerDocument.querySelectorAll(`[data-expected-for="${s.id}"]`).forEach((el) => {
                    el.textContent = s.arrived ? '—' : (s.expected ?? '—');
                });
            });

            if (!stopsEl) return;
            const mine = new Set(data.children.map((c) => c.stop_id).filter(Boolean));
            stopsEl.innerHTML = data.stops.map((s) => {
                const style = STATE_STYLE[s.state];
                return `
                    <li class="flex items-center gap-3 py-2">
                        <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full border-2 text-xs font-bold" style="border-color:${style.color};background:${style.fill}">${esc(s.order)}</span>
                        <span class="flex-1 ${mine.has(s.id) ? 'font-bold text-blue-800' : ''}">${esc(s.name)}${mine.has(s.id) ? ' · your stop' : ''}</span>
                        <span class="text-right text-sm tabular-nums text-gray-600">${s.arrived ? `Reached ${esc(s.arrived)}` : `${esc(style.label)} · ${esc(s.expected ?? s.scheduled ?? '—')}`}</span>
                    </li>`;
            }).join('');
        }

        async function refresh() {
            try {
                const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (!response.ok) throw new Error(`HTTP ${response.status}`);
                const data = await response.json();

                refreshMs = (data.refresh_seconds || 10) * 1000;
                drawMap(data);
                drawSummary(data);
                drawChildren(data);
                drawStops(data);
                if (updatedEl) updatedEl.textContent = `Updated ${data.generated_at} · refreshes every ${refreshMs / 1000} s`;
            } catch (error) {
                if (updatedEl) updatedEl.textContent = 'Could not reach the server, retrying…';
            } finally {
                clearTimeout(timer);
                timer = setTimeout(refresh, refreshMs);
            }
        }

        refresh();
    }

    document.querySelectorAll('[data-live-trip]').forEach(initPanel);
})();
