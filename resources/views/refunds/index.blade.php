@extends('layouts.app')

@php
    $money = fn ($value) => 'BDT '.number_format((float) $value, 2);
@endphp

@section('content')
<div class="mx-auto max-w-5xl space-y-6">
    <div>
        <a href="{{ route('dashboard') }}" class="text-sm text-gray-600 hover:underline">&larr; Dashboard</a>
        <h1 class="mt-1 text-2xl font-bold">Refunds</h1>
        <p class="text-sm text-gray-600">Online payments the gateway took but that could not be applied to the invoice, and could not be returned automatically. Return the money, then record the refund reference here.</p>
    </div>

    <section aria-labelledby="due-heading" class="space-y-3">
        <h2 id="due-heading" class="text-lg font-bold">Waiting for a refund ({{ $due->count() }})</h2>

        @forelse ($due as $attempt)
            <div class="rounded-xl bg-white p-4 shadow">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <p class="font-semibold">{{ $money($attempt->amount) }} &middot; {{ $attempt->invoice->student->name }} ({{ $attempt->invoice->billing_month }})</p>
                        <p class="text-sm text-gray-600">{{ ucfirst($attempt->method) }} {{ $attempt->account }} &middot; paid by {{ $attempt->user->name }} &middot; {{ $attempt->completed_at?->format('j M Y, g:i A') }}</p>
                        <p class="text-xs text-gray-500">Gateway reference {{ $attempt->gateway_reference }}</p>
                        <p class="mt-1 text-sm text-red-700">{{ $attempt->failure_reason }}</p>
                    </div>
                    <a href="{{ route('invoices.show', $attempt->invoice) }}" class="text-sm text-gray-600 underline">Invoice</a>
                </div>

                <div class="mt-3 flex flex-wrap items-end gap-3">
                    <form method="POST" action="{{ route('refunds.retry', $attempt) }}">
                        @csrf
                        <button class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-semibold hover:bg-gray-50">Try the gateway refund again</button>
                    </form>

                    <form method="POST" action="{{ route('refunds.mark-refunded', $attempt) }}" class="flex flex-wrap items-end gap-2">
                        @csrf
                        <div>
                            <label for="ref-{{ $attempt->id }}" class="block text-xs font-medium">Refund reference</label>
                            <input id="ref-{{ $attempt->id }}" name="refund_reference" required maxlength="150" class="mt-1 w-48 rounded-lg border border-gray-300 px-2 py-1.5 text-sm">
                        </div>
                        <div>
                            <label for="notes-{{ $attempt->id }}" class="block text-xs font-medium">Notes (optional)</label>
                            <input id="notes-{{ $attempt->id }}" name="notes" maxlength="500" class="mt-1 w-56 rounded-lg border border-gray-300 px-2 py-1.5 text-sm">
                        </div>
                        <button class="rounded-lg bg-amber-500 px-3 py-1.5 text-sm font-semibold text-gray-900 hover:bg-amber-400">I refunded it by hand</button>
                    </form>
                </div>
            </div>
        @empty
            <div class="rounded-xl bg-white p-6 text-gray-600 shadow">No payment is waiting for a refund.</div>
        @endforelse

        @error('refund')
            <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
        @enderror
        @error('refund_reference')
            <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
        @enderror
    </section>

    <section aria-labelledby="done-heading" class="space-y-3">
        <h2 id="done-heading" class="text-lg font-bold">Recently refunded</h2>

        @forelse ($done as $attempt)
            <div class="rounded-xl bg-white p-4 text-sm shadow">
                <p class="font-semibold">{{ $money($attempt->amount) }} &middot; {{ $attempt->invoice->student->name }}</p>
                <p class="text-gray-600">Reference {{ $attempt->refund_reference }} &middot; {{ $attempt->refunded_at?->format('j M Y, g:i A') }}@if ($attempt->refunder) by {{ $attempt->refunder->name }}@endif</p>
                @if ($attempt->refund_notes)<p class="text-gray-600">{{ $attempt->refund_notes }}</p>@endif
            </div>
        @empty
            <div class="rounded-xl bg-white p-6 text-gray-600 shadow">Nothing refunded yet.</div>
        @endforelse
    </section>
</div>
@endsection
