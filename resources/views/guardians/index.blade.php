@extends('layouts.app')

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <a href="{{ route('dashboard') }}" class="text-sm text-gray-600 hover:underline">&larr; Dashboard</a>
            <h1 class="mt-1 text-2xl font-bold">Guardians</h1>
            <p class="text-sm text-gray-600">Link each guardian to the children they are responsible for.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('pickups.index', ['status' => 'pending']) }}"
               class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-100">
                Review pickup requests
            </a>
            <a href="{{ route('guardians.create') }}"
               class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">
                Add guardian
            </a>
        </div>
    </div>

    @if ($guardians->isEmpty())
        <div class="rounded-xl bg-white p-6 text-gray-600 shadow">No guardians have been added for this provider yet.</div>
    @else
        {{-- relative: the sr-only header text is absolutely positioned and would otherwise escape this scroller and widen the whole page on a phone --}}
        <div class="relative overflow-x-auto rounded-xl bg-white shadow">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                    <tr>
                        <th scope="col" class="px-4 py-3">Guardian</th>
                        <th scope="col" class="px-4 py-3">Contact</th>
                        <th scope="col" class="px-4 py-3">Linked children</th>
                        <th scope="col" class="px-4 py-3"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($guardians as $guardian)
                        <tr>
                            <td class="px-4 py-3 font-medium">{{ $guardian->user->name }}</td>
                            <td class="px-4 py-3 text-gray-600">{{ $guardian->user->email ?? $guardian->user->phone ?? '—' }}</td>
                            <td class="px-4 py-3">
                                @forelse ($guardian->students as $student)
                                    <span class="mr-1 inline-block rounded-full bg-gray-100 px-2 py-0.5 text-xs">{{ $student->name }}</span>
                                @empty
                                    <span class="text-gray-500">None linked</span>
                                @endforelse
                            </td>
                            <td class="px-4 py-3 text-right">
                                <a href="{{ route('guardians.edit', $guardian) }}" aria-label="Link children for {{ $guardian->user->name }}"
                                   class="rounded-lg bg-amber-500 px-3 py-1.5 text-xs font-semibold text-gray-900 hover:bg-amber-400">
                                    Link children
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
