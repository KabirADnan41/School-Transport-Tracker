@extends('layouts.app')

@section('content')
<div class="space-y-4">
    <div class="rounded-xl bg-white p-6 shadow">
        <a href="{{ route('dashboard') }}" class="text-sm text-gray-600 hover:underline">&larr; Dashboard</a>
        <h1 class="mt-1 text-2xl font-bold">{{ $isGuardian ? 'Report an absence' : 'Planned absences' }}</h1>
        <p class="mt-1 text-sm text-gray-600">
            @if ($isGuardian)
                Tell us when your child will not ride. You can add or cancel an absence until {{ $cutoff }} on its first day.
            @else
                Absences reported by guardians, from today onwards.
            @endif
        </p>
    </div>

    @if ($isGuardian && $students->isEmpty())
        <div class="rounded-xl border border-dashed border-gray-300 bg-white p-6 text-center text-sm text-gray-600">
            No child is linked to your account yet. Ask the provider to link one.
        </div>
    @elseif ($isGuardian)
        <form method="POST" action="{{ route('absences.store') }}" class="grid gap-4 rounded-xl bg-white p-6 shadow sm:grid-cols-2">
            @csrf
            <label class="text-sm font-medium sm:col-span-2">Child
                <select name="student_id" required class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2">
                    @foreach ($students as $student)
                        <option value="{{ $student->id }}" @selected((int) old('student_id') === $student->id)>{{ $student->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-sm font-medium">First day
                <input type="date" name="start_date" required min="{{ $firstDay->toDateString() }}"
                       value="{{ old('start_date', $firstDay->toDateString()) }}" class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2">
            </label>
            <label class="text-sm font-medium">Last day
                <input type="date" name="end_date" required min="{{ $firstDay->toDateString() }}"
                       value="{{ old('end_date', $firstDay->toDateString()) }}" class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2">
            </label>
            <label class="text-sm font-medium sm:col-span-2">Reason (optional)
                <input type="text" name="reason" maxlength="255" value="{{ old('reason') }}" class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2">
            </label>
            <button class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400 sm:col-span-2">
                Report absence
            </button>
        </form>
    @endif

    <section class="rounded-xl bg-white p-6 shadow">
        <h2 class="font-semibold">Current and upcoming</h2>
        <ul class="mt-2 divide-y divide-gray-100 text-sm">
            @forelse ($absences as $absence)
                <li class="flex flex-wrap items-center justify-between gap-3 py-3">
                    <div>
                        <p class="font-medium">
                            {{ $absence->student->name }}
                            @unless ($isGuardian)
                                <span class="font-normal text-gray-500">· {{ $absence->student->route?->name ?? 'No route' }}</span>
                            @endunless
                        </p>
                        <p class="text-gray-600">
                            {{ $absence->start_date->format('D, j M Y') }}
                            @unless ($absence->start_date->isSameDay($absence->end_date))
                                to {{ $absence->end_date->format('D, j M Y') }}
                            @endunless
                            @if ($absence->reason) · {{ $absence->reason }} @endif
                        </p>
                        @unless ($isGuardian)
                            <p class="text-xs text-gray-500">Reported by {{ $absence->guardian->user?->name ?? 'a guardian' }}</p>
                        @endunless
                    </div>

                    @if ($absence->status === \App\Models\AbsenceRequest::STATUS_CANCELLED)
                        @include('partials.badge', ['tone' => 'gray', 'label' => 'Cancelled'])
                    @elseif ($isGuardian && $absence->canBeCancelled())
                        <form method="POST" action="{{ route('absences.cancel', $absence) }}">
                            @csrf
                            <button class="rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium hover:bg-gray-100">Cancel</button>
                        </form>
                    @else
                        @include('partials.badge', ['tone' => 'blue', 'label' => 'Reported'])
                    @endif
                </li>
            @empty
                <li class="py-3 text-gray-500">No absences reported.</li>
            @endforelse
        </ul>
        {{ $absences->links() }}
    </section>
</div>
@endsection
