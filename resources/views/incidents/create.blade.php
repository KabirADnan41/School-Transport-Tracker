@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-xl space-y-4">
    <div>
        <a href="{{ route('incidents.index') }}" class="text-sm text-gray-600 hover:underline">&larr; All incidents</a>
        <h1 class="mt-1 text-2xl font-bold">Report an incident</h1>
        <p class="text-sm text-gray-600">Dispatch is notified immediately when an incident is submitted.</p>
    </div>

    <form method="POST" action="{{ route('incidents.store') }}" enctype="multipart/form-data" class="space-y-4 rounded-xl bg-white p-6 shadow">
        @csrf

        <div>
            <label for="category" class="block text-sm font-medium">Category</label>
            <select id="category" name="category" required
                    @error('category') aria-invalid="true" aria-describedby="category-error" @enderror
                    class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                <option value="">Choose incident category</option>
                @foreach ($categories as $key => $label)
                    <option value="{{ $key }}" @selected(old('category') === $key)>{{ $label }}</option>
                @endforeach
            </select>
            @error('category')
                <p id="category-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
            @enderror
        </div>

        <div>
            <label for="trip_id" class="block text-sm font-medium">Trip (optional)</label>
            <select id="trip_id" name="trip_id"
                    @error('trip_id') aria-invalid="true" aria-describedby="trip_id-error" @enderror
                    class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                <option value="">Not tied to a specific trip</option>
                @foreach ($trips as $trip)
                    <option value="{{ $trip->id }}" @selected((string) old('trip_id', $selectedTripId) === (string) $trip->id)>
                        {{ $trip->route->name }} · {{ ucfirst($trip->shift) }} · {{ $trip->trip_date->format('j M Y') }}
                    </option>
                @endforeach
            </select>
            @error('trip_id')
                <p id="trip_id-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
            @enderror
        </div>

        <div>
            <label for="description" class="block text-sm font-medium">Description</label>
            <textarea id="description" name="description" rows="4" required maxlength="2000"
                      @error('description') aria-invalid="true" aria-describedby="description-error" @enderror
                      placeholder="Describe what happened, location, and any immediate action taken..."
                      class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">{{ old('description') }}</textarea>
            @error('description')
                <p id="description-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
            @enderror
        </div>

        <div>
            <label for="photo" class="block text-sm font-medium">Photo (optional)</label>
            <input id="photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp"
                   aria-describedby="photo-help @error('photo')photo-error @enderror"
                   @error('photo') aria-invalid="true" @enderror
                   class="mt-1 block w-full text-sm">
            <p id="photo-help" class="mt-1 text-xs text-gray-500">JPG, PNG or WebP, up to 4 MB. Visible only to authorised staff.</p>
            @error('photo')
                <p id="photo-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
            @enderror
        </div>

        <div class="flex justify-end gap-3">
            <a href="{{ route('incidents.index') }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-100">Cancel</a>
            <button type="submit" class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">
                Submit incident
            </button>
        </div>
    </form>
</div>
@endsection
