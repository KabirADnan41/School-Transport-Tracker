@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-2xl space-y-6">
    <div class="flex items-center justify-between">
        <h1 class="text-2xl font-bold text-gray-900">Create New Route</h1>
        <a href="{{ route('routes.index') }}" class="text-sm font-medium text-gray-600 hover:text-gray-900">
            &larr; Back to Routes
        </a>
    </div>

    <div class="rounded-xl bg-white p-6 shadow">
        <form method="POST" action="{{ route('routes.store') }}" class="space-y-5">
            @csrf

            <div>
                <label for="name" class="block text-sm font-medium text-gray-700">Route Name *</label>
                <input type="text" name="name" id="name" required value="{{ old('name') }}" placeholder="e.g. Dhanmondi Line"
                    class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-amber-500 focus:outline-none">
            </div>

            <div>
                <label for="monthly_fee" class="block text-sm font-medium text-gray-700">Monthly Transport Fee (BDT) *</label>
                <input type="number" step="0.01" min="0" name="monthly_fee" id="monthly_fee" required value="{{ old('monthly_fee', '0.00') }}"
                    class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-amber-500 focus:outline-none">
            </div>

            <div class="flex items-center gap-2">
                <input type="checkbox" name="is_active" id="is_active" value="1" {{ old('is_active', '1') ? 'checked' : '' }}
                    class="h-4 w-4 rounded border-gray-300 text-amber-600 focus:ring-amber-500">
                <label for="is_active" class="text-sm font-medium text-gray-700">Active (available for trip generation & student enrollment)</label>
            </div>

            <div class="pt-4 flex items-center justify-end gap-3 border-t border-gray-100">
                <a href="{{ route('routes.index') }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    Cancel
                </a>
                <button type="submit" class="rounded-lg bg-amber-500 px-5 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">
                    Create & Configure Stops
                </button>
            </div>
        </form>
    </div>
</div>
@endsection
