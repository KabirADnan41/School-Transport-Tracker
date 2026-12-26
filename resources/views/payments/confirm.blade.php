@extends('layouts.app')

@php
    $wallet = ['bkash' => 'bKash', 'nagad' => 'Nagad'][$attempt->method] ?? ucfirst($attempt->method);
    $field = 'mt-1 w-full rounded-lg border border-gray-300 px-3 py-2';
@endphp

@section('content')
<div class="mx-auto max-w-md space-y-4">
    <a href="{{ route('invoices.show', $attempt->invoice_id) }}" class="text-sm text-gray-600 hover:underline">&larr; Back to the invoice</a>

    <div class="rounded-xl bg-white p-6 shadow">
        <h1 class="text-xl font-bold">Approve the {{ $wallet }} payment</h1>
        <p class="mt-1 text-sm text-gray-600">
            BDT {{ number_format((float) $attempt->amount, 2) }} for {{ $attempt->invoice->student->name }}
            from {{ $wallet }} number <strong>{{ $attempt->account }}</strong>.
        </p>

        @if ($sandbox && session('sandbox_code'))
            <p class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                <strong>Test mode:</strong> the code {{ $wallet }} would SMS you is <span class="font-mono text-base font-bold">{{ session('sandbox_code') }}</span>. PIN: <span class="font-mono font-bold">12345</span>.
            </p>
        @endif

        @if ($expired)
            <p class="mt-4 rounded-lg bg-red-50 p-3 text-sm text-red-800">This payment has expired. Send a new code to continue.</p>
        @else
            <form method="POST" action="{{ route('payment-attempts.confirm', $attempt) }}" class="mt-4 space-y-4" autocomplete="off">
                @csrf
                <label class="block text-sm">
                    <span class="font-medium">Confirmation code</span>
                    <input type="text" name="code" inputmode="numeric" maxlength="6" required autofocus class="{{ $field }}">
                </label>
                <label class="block text-sm">
                    <span class="font-medium">{{ $wallet }} PIN</span>
                    <input type="password" name="pin" inputmode="numeric" required class="{{ $field }}">
                </label>
                @error('code') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                @error('pin') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                <button class="w-full rounded-lg bg-amber-500 px-4 py-2.5 text-sm font-semibold text-gray-900 hover:bg-amber-400">Confirm payment</button>
            </form>
        @endif

        <form method="POST" action="{{ route('payment-attempts.resend', $attempt) }}" class="mt-3 text-center">
            @csrf
            <button class="text-sm text-gray-600 underline hover:text-gray-900">Send a new code</button>
        </form>
    </div>
</div>
@endsection
