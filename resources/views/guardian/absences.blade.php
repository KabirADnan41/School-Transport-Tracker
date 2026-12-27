@extends('layouts.app')

@section('content')
@php $isGuardian = $children !== null; @endphp
<div class="mx-auto max-w-3xl space-y-4">
    <div>
        <a href="{{ route('dashboard') }}" class="text-sm text-gray-600 hover:underline">&larr; Dashboard</a>
        <h1 class="mt-1 text-2xl font-bold">{{ $isGuardian ? 'Absences' : 'Planned absences' }}</h1>
        <p class="text-sm text-gray-600">
            @if ($isGuardian)
                Tell us when your child will not ride. Report or cancel before {{ config('transport.absence.cutoff_time') }} on the first day of the absence.
            @else
                Absences reported by guardians.
            @endif
        </p>
    </div>

    @if ($isGuardian && $children->isEmpty())
        <div class="rounded-xl bg-white p-6 text-gray-600 shadow">No children are linked to your account yet. Ask your provider admin to link them.</div>
    @elseif ($isGuardian)
        <form method="POST" action="{{ route('absences.store') }}" class="grid gap-3 rounded-xl bg-white p-4 shadow sm:grid-cols-2">
            @csrf
            <div>
                <label for="student_id" class="block text-sm font-medium">Child</label>
                <select id="student_id" name="student_id" required
                        @error('student_id') aria-invalid="true" aria-describedby="student_id-error" @enderror
                        class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                    @foreach ($children as $child)
                        <option value="{{ $child->id }}" @selected((int) old('student_id') === $child->id)>{{ $child->name }}</option>
                    @endforeach
                </select>
                @error('student_id')
                    <p id="student_id-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
                @enderror
            </div>
            <div>
                <label for="reason" class="block text-sm font-medium">Reason (optional)</label>
                <input id="reason" name="reason" type="text" maxlength="255" value="{{ old('reason') }}"
                       @error('reason') aria-invalid="true" aria-describedby="reason-error" @enderror
                       class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                @error('reason')
                    <p id="reason-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
                @enderror
            </div>
            <div>
                <label for="start_date" class="block text-sm font-medium">First day</label>
                <input id="start_date" name="start_date" type="date" required min="{{ today()->toDateString() }}" value="{{ old('start_date') }}"
                       @error('start_date') aria-invalid="true" aria-describedby="start_date-error" @enderror
                       class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                @error('start_date')
                    <p id="start_date-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
                @enderror
            </div>
            <div>
                <label for="end_date" class="block text-sm font-medium">Last day (leave empty for one day)</label>
                <input id="end_date" name="end_date" type="date" min="{{ today()->toDateString() }}" value="{{ old('end_date') }}"
                       @error('end_date') aria-invalid="true" aria-describedby="end_date-error" @enderror
                       class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                @error('end_date')
                    <p id="end_date-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
                @enderror
            </div>
            <div class="sm:col-span-2">
                <button type="submit" class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">Report absence</button>
            </div>
        </form>
    @endif

    @if ($absences->isEmpty())
        <div class="rounded-xl bg-white p-6 text-gray-600 shadow">No absences have been reported.</div>
    @else
        <div class="relative overflow-x-auto rounded-xl bg-white shadow">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                    <tr>
                        <th scope="col" class="px-4 py-3">Child</th>
                        <th scope="col" class="px-4 py-3">Dates</th>
                        <th scope="col" class="px-4 py-3">Reason</th>
                        <th scope="col" class="px-4 py-3">Status</th>
                        @if ($isGuardian)
                            <th scope="col" class="px-4 py-3"><span class="sr-only">Actions</span></th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($absences as $absence)
                        <tr>
                            <td class="px-4 py-3 font-medium">{{ $absence->student->name }}</td>
                            <td class="whitespace-nowrap px-4 py-3">
                                {{ $absence->start_date->format('j M Y') }}
                                @unless ($absence->end_date->isSameDay($absence->start_date))
                                    – {{ $absence->end_date->format('j M Y') }}
                                @endunless
                            </td>
                            <td class="px-4 py-3">{{ $absence->reason ?? '—' }}</td>
                            <td class="px-4 py-3">
                                @include('partials.badge', $absence->status === \App\Models\AbsenceRequest::STATUS_ACTIVE
                                    ? ['tone' => 'amber', 'label' => 'Absent']
                                    : ['tone' => 'gray', 'label' => 'Cancelled'])
                            </td>
                            @if ($isGuardian)
                                <td class="px-4 py-3 text-right">
                                    @if ($absence->isCancellable())
                                        <form method="POST" action="{{ route('absences.cancel', $absence) }}" onsubmit="return confirm('Cancel this absence? Your child will be expected on the bus.')">
                                            @csrf
                                            <button type="submit" aria-label="Cancel absence of {{ $absence->student->name }} from {{ $absence->start_date->format('j M Y') }}"
                                                    class="rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium hover:bg-gray-100">Cancel</button>
                                        </form>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        {{ $absences->links() }}
    @endif
</div>
@endsection
