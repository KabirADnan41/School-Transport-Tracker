@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-2xl space-y-4">
    <a href="{{ route('students.index') }}" class="text-sm text-gray-600 hover:underline">&larr; Students</a>

    <form method="POST" action="{{ route('students.update', $student) }}" class="space-y-4 rounded-xl bg-white p-6 shadow">
        @csrf @method('PUT')
        <h1 class="text-2xl font-bold">Edit student</h1>
        @include('students._form')
        <div class="flex justify-end gap-2">
            <a href="{{ route('students.index') }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-100">Cancel</a>
            <button class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">Save</button>
        </div>
    </form>
</div>
@endsection
