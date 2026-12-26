@php
    $select = 'mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 font-normal';
    // Stops are only offered for the chosen route, in route order.
    $stopsByRoute = $routes->mapWithKeys(fn ($r) => [$r->id => $r->routeStops->map(fn ($rs) => ['id' => $rs->stop_id, 'name' => $rs->stop->name])->values()]);
    $selectedRoute = old('route_id', $student->route_id);
    $selectedStop = old('stop_id', $student->stop_id);
@endphp

<div class="grid gap-4 sm:grid-cols-2">
    @include('partials.field', ['name' => 'name', 'label' => 'Student name', 'value' => $student->name, 'required' => true])
    @include('partials.field', ['name' => 'grade', 'label' => 'Grade / class', 'value' => $student->grade, 'attrs' => ['maxlength' => 20]])
</div>

<div class="grid gap-4 sm:grid-cols-2">
    <label class="block text-sm font-medium">Route
        <select name="route_id" id="route_id" class="{{ $select }}">
            <option value="">Not assigned</option>
            @foreach ($routes as $route)
                <option value="{{ $route->id }}" @selected((int) $selectedRoute === $route->id)>{{ $route->name }}</option>
            @endforeach
        </select>
        @error('route_id')<span class="mt-1 block text-xs font-normal text-red-700">{{ $message }}</span>@enderror
    </label>
    <label class="block text-sm font-medium">Stop
        <select name="stop_id" id="stop_id" class="{{ $select }}"></select>
        @error('stop_id')<span class="mt-1 block text-xs font-normal text-red-700">{{ $message }}</span>@enderror
    </label>
</div>

<label class="block text-sm font-medium">Status
    <select name="status" class="{{ $select }}">
        @foreach (['active', 'suspended', 'inactive'] as $status)
            <option value="{{ $status }}" @selected(old('status', $student->status) === $status)>{{ ucfirst($status) }}</option>
        @endforeach
    </select>
    <span class="mt-1 block text-xs font-normal text-gray-500">Unpaid fees suspend a student automatically and payment lifts it. Choosing Suspended here stops service by hand, and only you can lift it. Inactive students do not ride or get billed.</span>
</label>

<script>
    (function () {
        var stopsByRoute = @json($stopsByRoute);
        var route = document.getElementById('route_id');
        var stop = document.getElementById('stop_id');
        var selected = @json($selectedStop ? (int) $selectedStop : null);

        function fill() {
            var stops = stopsByRoute[route.value] || [];
            stop.innerHTML = '';
            var none = document.createElement('option');
            none.value = '';
            none.textContent = route.value ? 'Choose a stop' : 'Choose a route first';
            stop.appendChild(none);
            stops.forEach(function (s) {
                var option = document.createElement('option');
                option.value = s.id;
                option.textContent = s.name;
                if (s.id === selected) option.selected = true;
                stop.appendChild(option);
            });
        }

        route.addEventListener('change', function () { selected = null; fill(); });
        fill();
    })();
</script>
