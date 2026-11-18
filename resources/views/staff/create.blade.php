@extends('layouts.app')

{{-- Used for both adding ($member is null) and editing a staff account. --}}
@section('content')
<div class="mx-auto max-w-xl space-y-4">
    <a href="{{ route('staff.index') }}" class="text-sm text-gray-600 hover:underline">&larr; Staff &amp; crews</a>

    <form method="POST" action="{{ $member ? route('staff.update', $member) : route('staff.store') }}" class="space-y-4 rounded-xl bg-white p-6 shadow">
        @csrf
        @if ($member) @method('PUT') @endif
        <h1 class="text-2xl font-bold">{{ $member ? 'Edit staff member' : 'Add staff member' }}</h1>

        @include('partials.field', ['name' => 'name', 'label' => 'Full name', 'value' => $member?->name, 'required' => true])
        <div class="grid gap-4 sm:grid-cols-2">
            @include('partials.field', ['name' => 'email', 'label' => 'Email', 'type' => 'email', 'value' => $member?->email])
            @include('partials.field', ['name' => 'phone', 'label' => 'Phone', 'type' => 'tel', 'value' => $member?->phone])
        </div>
        <p class="-mt-2 text-xs text-gray-500">At least one of email or phone is needed to sign in.</p>

        @if ($member)
            <p class="text-sm"><span class="font-medium">Role:</span> {{ $member->roleLabel() }}</p>
        @else
            <label class="block text-sm font-medium">Role
                <select name="role" class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 font-normal" required>
                    @foreach ($roles as $role)
                        <option value="{{ $role }}" @selected(old('role') === $role)>{{ \App\Models\User::ROLES[$role] }}</option>
                    @endforeach
                </select>
                @error('role')<span class="mt-1 block text-xs font-normal text-red-700">{{ $message }}</span>@enderror
            </label>
        @endif

        @include('partials.field', ['name' => 'password', 'label' => $member ? 'New password (leave blank to keep)' : 'Password (min. 8 characters)', 'type' => 'password', 'required' => ! $member, 'attrs' => ['autocomplete' => 'new-password']])

        @if ($member)
            <label class="flex items-center gap-2 text-sm font-medium">
                <input type="hidden" name="is_active" value="0">
                <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $member->is_active)) class="rounded border-gray-300"> Active (can sign in)
            </label>
        @endif

        <div class="flex justify-end gap-2">
            <a href="{{ route('staff.index') }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-100">Cancel</a>
            <button class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">{{ $member ? 'Save' : 'Add staff member' }}</button>
        </div>
    </form>
</div>
@endsection
