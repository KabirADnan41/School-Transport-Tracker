@extends('layouts.app')

@php
    $severityTone = ['minor' => 'amber', 'major' => 'orange', 'critical' => 'red'];
    $statusTone = ['open' => 'red', 'acknowledged' => 'amber', 'resolved' => 'green'];
    $typeLabel = ['delay' => 'Delay', 'late_start' => 'Late start', 'vehicle_unfit' => 'Vehicle unfit', 'unattended_drop' => 'Unattended drop', 'headcount_mismatch' => 'Missing child', 'pin_lock' => 'Handover locked', 'checklist' => 'Checklist'];
@endphp

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-4 rounded-xl bg-white p-6 shadow">
        <div>
            <h1 class="text-2xl font-bold">Alerts</h1>
            <p class="mt-1 text-gray-600">Late buses are detected automatically every minute, with the likely reasons behind each delay.</p>
        </div>
        <form method="POST" action="{{ route('alerts.check') }}">
            @csrf
            <button class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">Check for delays now</button>
        </form>
    </div>

    <nav class="flex gap-2 text-sm" aria-label="Filter alerts">
        @foreach ($filters as $option)
            <a href="{{ route('alerts.index', ['status' => $option]) }}"
               @class([
                   'rounded-full px-3 py-1 font-medium',
                   'bg-gray-900 text-white' => $filter === $option,
                   'bg-white text-gray-700 shadow-sm hover:bg-gray-100' => $filter !== $option,
               ])>{{ ucfirst($option) }}</a>
        @endforeach
    </nav>

    @forelse ($alerts as $alert)
        <article class="rounded-xl bg-white p-5 shadow">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="flex flex-wrap items-center gap-2">
                    @include('partials.badge', ['tone' => $severityTone[$alert->severity] ?? 'gray', 'label' => ucfirst($alert->severity)])
                    @include('partials.badge', ['tone' => 'gray', 'label' => $typeLabel[$alert->type] ?? ucfirst($alert->type)])
                    @include('partials.badge', ['tone' => $statusTone[$alert->status] ?? 'gray', 'label' => ucfirst($alert->status)])
                    <span class="text-xs text-gray-500">{{ $alert->updated_at->diffForHumans() }}</span>
                </div>

                <div class="flex gap-2">
                    @if ($alert->trip)
                        <a href="{{ route('trips.show', $alert->trip) }}" class="rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium hover:bg-gray-100">View trip</a>
                    @endif
                    @if ($alert->status === 'open')
                        <form method="POST" action="{{ route('alerts.acknowledge', $alert) }}">
                            @csrf
                            <button class="rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium hover:bg-gray-100">Acknowledge</button>
                        </form>
                    @endif
                    @if ($alert->status !== 'resolved' && ! ($alert->type === 'unattended_drop' && $alert->boardingEvent?->isUnattendedOpen()))
                        <form method="POST" action="{{ route('alerts.resolve', $alert) }}">
                            @csrf
                            <button class="rounded-lg bg-gray-900 px-3 py-1.5 text-xs font-semibold text-white hover:bg-gray-700">Resolve</button>
                        </form>
                    @endif
                </div>
            </div>

            <p class="mt-3 font-medium">{{ $alert->message }}</p>
            @include('partials.delay-causes', ['causes' => $alert->causes])
        </article>
    @empty
        <div class="rounded-xl border border-dashed border-gray-300 bg-white p-10 text-center text-gray-600">
            No {{ $filter === 'all' ? '' : $filter }} alerts.
        </div>
    @endforelse

    {{ $alerts->links() }}
</div>
@endsection
