@extends('layouts.app')

@section('content')
@php($linkedIds = old('student_ids', $guardian->students->pluck('id')->all()))
<div class="mx-auto max-w-2xl space-y-4">
    <div>
        <a href="{{ route('guardians.index') }}" class="text-sm text-gray-600 hover:underline">&larr; Guardians</a>
        <h1 class="mt-1 text-2xl font-bold">Link children to {{ $guardian->user->name }}</h1>
        <p class="text-sm text-gray-600">Tick every child this guardian is responsible for.</p>
    </div>

    <form method="POST" action="{{ route('guardians.students.update', $guardian) }}" class="space-y-4 rounded-xl bg-white p-6 shadow">
        @csrf
        @method('PUT')

        <fieldset>
            <legend class="text-sm font-semibold">Children at {{ $guardian->provider->name ?? 'this provider' }}</legend>

            @forelse ($students as $student)
                <div class="mt-2 flex items-center gap-3">
                    <input type="checkbox" name="student_ids[]" value="{{ $student->id }}" id="student-{{ $student->id }}"
                           class="h-4 w-4 rounded border-gray-300"
                           @checked(in_array($student->id, array_map('intval', (array) $linkedIds), true))>
                    <label for="student-{{ $student->id }}" class="text-sm">
                        {{ $student->name }}
                        @if ($student->grade)
                            <span class="text-gray-500">· Grade {{ $student->grade }}</span>
                        @endif
                        @if ($student->status !== 'active')
                            <span class="text-gray-500">· {{ ucfirst($student->status) }}</span>
                        @endif
                    </label>
                </div>
            @empty
                <p class="mt-2 text-sm text-gray-600">There are no students to link yet.</p>
            @endforelse
        </fieldset>

        <p class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
            Unlinking a child also removes the pickup people this guardian nominated for that child.
        </p>

        <div class="flex justify-end gap-3">
            <a href="{{ route('guardians.index') }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-100">Cancel</a>
            <button type="submit" class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">Save links</button>
        </div>
    </form>
</div>
@endsection
