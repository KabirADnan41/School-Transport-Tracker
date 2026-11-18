@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-3xl space-y-4">
    <div>
        <a href="{{ route('dashboard') }}" class="text-sm text-gray-600 hover:underline">&larr; Dashboard</a>
        <h1 class="mt-1 text-2xl font-bold">Holidays</h1>
        <p class="text-sm text-gray-600">No trips are generated on these dates. They apply only to your own transport service.</p>
    </div>

    <form method="POST" action="{{ route('holidays.store') }}" class="flex flex-wrap items-start gap-3 rounded-xl bg-white p-4 shadow">
        @csrf
        <div>
            <label for="date" class="block text-sm font-medium">Date</label>
            <input id="date" name="date" type="date" required value="{{ old('date') }}"
                   @error('date') aria-invalid="true" aria-describedby="date-error" @enderror
                   class="mt-1 rounded-lg border border-gray-300 px-3 py-2 text-sm">
            @error('date')
                <p id="date-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
            @enderror
        </div>
        <div class="min-w-[12rem] flex-1">
            <label for="name" class="block text-sm font-medium">Name</label>
            <input id="name" name="name" type="text" required maxlength="120" value="{{ old('name') }}"
                   @error('name') aria-invalid="true" aria-describedby="name-error" @enderror
                   class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
            @error('name')
                <p id="name-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
            @enderror
        </div>
        {{-- items-start keeps the inputs level when only one field shows an error line; mt-6 (1.5rem) = label line (1.25rem) + input mt-1 (0.25rem), so the button top lines up with the inputs at every width where it shares their row --}}
        <button type="submit" class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400 mt-6">Add holiday</button>
    </form>

    @if ($holidays->isEmpty())
        <div class="rounded-xl bg-white p-6 text-gray-600 shadow">No holidays have been added yet.</div>
    @else
        {{-- relative: the sr-only header text is absolutely positioned and would otherwise escape this scroller and widen the page on a phone --}}
        <div class="relative overflow-x-auto rounded-xl bg-white shadow">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                    <tr>
                        <th scope="col" class="px-4 py-3">Date</th>
                        <th scope="col" class="px-4 py-3">Name</th>
                        <th scope="col" class="px-4 py-3"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($holidays as $holiday)
                        <tr>
                            <td class="px-4 py-3 font-medium">
                                {{ $holiday->date->format('D, j M Y') }}
                                @if ($holiday->date->lt($today))
                                    <span class="ml-1 text-xs font-normal text-gray-500">(past)</span>
                                @endif
                            </td>
                            <td class="px-4 py-3">{{ $holiday->name }}</td>
                            <td class="px-4 py-3 text-right">
                                <form method="POST" action="{{ route('holidays.destroy', $holiday) }}" onsubmit="return confirm('Remove this holiday?')">
                                    @csrf @method('DELETE')
                                    <button type="submit" aria-label="Remove {{ $holiday->name }} on {{ $holiday->date->format('j M Y') }}"
                                            class="rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-medium hover:bg-gray-100">Remove</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        {{ $holidays->links() }}
    @endif
</div>
@endsection
