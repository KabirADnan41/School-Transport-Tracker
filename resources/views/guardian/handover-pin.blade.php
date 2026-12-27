@extends('layouts.app')

@section('content')
<div class="space-y-4">
    <div class="rounded-xl bg-white p-6 shadow">
        <a href="{{ route('dashboard') }}" class="text-sm text-gray-600 hover:underline">&larr; Dashboard</a>
        <h1 class="mt-1 text-2xl font-bold">Handover PIN</h1>
        <p class="mt-1 text-sm text-gray-600">
            Tell this PIN to the bus attendant only when you are receiving your child. It changes every day. Do not share it.
        </p>
    </div>

    @if ($guardian->pin_locked)
        <div class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800" role="alert">
            Handover is locked because three wrong PINs were entered. Please contact your transport provider.
        </div>
    @endif

    @if ($guardian->students->isEmpty())
        <div class="rounded-xl border border-dashed border-gray-300 bg-white p-6 text-center text-sm text-gray-600">
            No children are linked to your account yet.
        </div>
    @else
        <div class="rounded-xl bg-white p-6 text-center shadow">
            <p class="text-sm text-gray-600">Today, {{ today()->format('j M Y') }}, for {{ $guardian->students->pluck('name')->join(', ', ' and ') }}</p>
            <p class="mt-2 text-5xl font-extrabold tracking-widest tabular-nums">{{ $pin }}</p>
        </div>
    @endif
</div>
@endsection
