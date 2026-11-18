@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-xl space-y-4">
    <div>
        <a href="{{ route('pickups.index') }}" class="text-sm text-gray-600 hover:underline">&larr; Authorised pickups</a>
        <h1 class="mt-1 text-2xl font-bold">Add a person who may collect your child</h1>
    </div>

    @if ($children->isEmpty())
        <div class="rounded-xl bg-white p-6 text-gray-600 shadow">
            No children are linked to your account yet. Ask your provider admin to link them first.
        </div>
    @else
        <form method="POST" action="{{ route('pickups.store') }}" enctype="multipart/form-data" class="space-y-4 rounded-xl bg-white p-6 shadow">
            @csrf

            <div>
                <label for="student_id" class="block text-sm font-medium">Child</label>
                <select id="student_id" name="student_id" required @error('student_id') aria-invalid="true" aria-describedby="student_id-error" @enderror class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                    <option value="">Choose a child</option>
                    @foreach ($children as $child)
                        <option value="{{ $child->id }}" @selected((string) old('student_id') === (string) $child->id)>{{ $child->name }}</option>
                    @endforeach
                </select>
                @error('student_id')
                    <p id="student_id-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label for="name" class="block text-sm font-medium">Full name</label>
                <input id="name" name="name" type="text" required maxlength="120" value="{{ old('name') }}"
                       @error('name') aria-invalid="true" aria-describedby="name-error" @enderror
                       class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                @error('name')
                    <p id="name-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label for="relation" class="block text-sm font-medium">Relation to the child</label>
                <input id="relation" name="relation" type="text" required maxlength="40" value="{{ old('relation') }}"
                       @error('relation') aria-invalid="true" aria-describedby="relation-error" @enderror
                       class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                @error('relation')
                    <p id="relation-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label for="phone" class="block text-sm font-medium">Phone number</label>
                <input id="phone" name="phone" type="tel" required maxlength="20" value="{{ old('phone') }}"
                       @error('phone') aria-invalid="true" aria-describedby="phone-error" @enderror
                       class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                @error('phone')
                    <p id="phone-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label for="photo" class="block text-sm font-medium">Photo</label>
                <input id="photo" name="photo" type="file" required accept="image/jpeg,image/png,image/webp"
                       class="mt-1 block w-full text-sm" aria-describedby="photo-help @error('photo')photo-error @enderror" @error('photo') aria-invalid="true" @enderror>
                <p id="photo-help" class="mt-1 text-xs text-gray-500">A clear face photo. JPG, PNG or WebP, up to 2 MB. It is only visible to you and your provider admin.</p>
                @error('photo')
                    <p id="photo-error" class="mt-1 text-xs text-red-700">{{ $message }}</p>
                @enderror
            </div>

            <div class="flex justify-end gap-3">
                <a href="{{ route('pickups.index') }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-100">Cancel</a>
                <button type="submit" class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">Submit for approval</button>
            </div>
        </form>
    @endif
</div>
@endsection
