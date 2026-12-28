@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-3xl space-y-4">
    <div>
        <a href="{{ route('notices.index') }}" class="text-sm text-gray-600 hover:underline">&larr; Notices</a>
        <h1 class="mt-1 text-2xl font-bold">Post a notice</h1>
        <p class="text-sm text-gray-600">Guardians of students on the chosen route are notified. A published notice cannot be edited or withdrawn.</p>
    </div>

    <form method="POST" action="{{ route('notices.store') }}" class="space-y-3 rounded-xl bg-white p-4 shadow"
          onsubmit="return confirm('Publish this notice now? It cannot be edited or withdrawn.')">
        @csrf
        <input type="hidden" name="submission_token" value="{{ $submissionToken }}">
        <div>
            <label for="route_id" class="block text-sm font-medium">Send to</label>
            <select id="route_id" name="route_id" required
                    @error('route_id') aria-invalid="true" aria-describedby="route_id-error" @enderror
                    class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                <option value="">Choose…</option>
                <option value="all" @selected(old('route_id') === 'all')>All routes</option>
                @foreach ($routes as $route)
                    <option value="{{ $route->id }}" @selected(old('route_id') == $route->id)>{{ $route->name }}@unless ($route->is_active) (inactive)@endunless</option>
                @endforeach
            </select>
            @error('route_id')
                <p id="route_id-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
            @enderror
        </div>
        <div>
            <label for="title" class="block text-sm font-medium">Title</label>
            <input id="title" name="title" type="text" required maxlength="150" value="{{ old('title') }}"
                   @error('title') aria-invalid="true" aria-describedby="title-error" @enderror
                   class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
            @error('title')
                <p id="title-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
            @enderror
        </div>
        <div>
            <label for="body" class="block text-sm font-medium">Message</label>
            <textarea id="body" name="body" rows="5" required maxlength="2000"
                      @error('body') aria-invalid="true" aria-describedby="body-error" @enderror
                      class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">{{ old('body') }}</textarea>
            @error('body')
                <p id="body-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
            @enderror
        </div>
        <button type="submit" class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">Publish notice</button>
    </form>
</div>
@endsection
