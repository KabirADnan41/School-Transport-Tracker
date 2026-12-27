@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-xl space-y-4">
    <a href="{{ route('guardians.index') }}" class="text-sm text-gray-600 hover:underline">&larr; Guardians</a>

    <form method="POST" action="{{ route('guardians.store') }}" class="space-y-4 rounded-xl bg-white p-6 shadow">
        @csrf
        <h1 class="text-2xl font-bold">Add guardian</h1>

        @include('partials.field', ['name' => 'name', 'label' => 'Full name', 'required' => true])
        <div class="grid gap-4 sm:grid-cols-2">
            @include('partials.field', ['name' => 'email', 'label' => 'Email', 'type' => 'email'])
            @include('partials.field', ['name' => 'phone', 'label' => 'Phone', 'type' => 'tel'])
        </div>
        <p class="-mt-2 text-xs text-gray-500">At least one of email or phone is needed to sign in.</p>

        @include('partials.field', ['name' => 'password', 'label' => 'Password (min. 8 characters)', 'type' => 'password', 'required' => true, 'attrs' => ['autocomplete' => 'new-password']])

        <div class="flex justify-end gap-2">
            <a href="{{ route('guardians.index') }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-100">Cancel</a>
            <button type="submit" class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">Add guardian</button>
        </div>
    </form>
</div>
@endsection
