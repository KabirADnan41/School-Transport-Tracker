@extends('layouts.app')

@php
    $statusTone = ['unpaid' => 'gray', 'partial' => 'amber', 'paid' => 'green', 'overdue' => 'red'];
    $money = fn ($value) => 'BDT '.number_format((float) $value, 2);
    $balance = (float) $invoice->balance();
    $daysOverdue = $invoice->daysOverdue();
    $graceDays = config('transport.billing.suspend_after_days');
@endphp

@section('content')
<div class="space-y-4">
    <a href="{{ route('invoices.index', $isAdmin ? ['month' => $invoice->billing_month] : []) }}" class="text-sm text-gray-600 hover:underline">&larr; Invoices</a>

    <div class="rounded-xl bg-white p-6 shadow">
        <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-2xl font-bold">{{ $invoice->student->name }}</h1>
            @include('partials.badge', ['tone' => $statusTone[$invoice->status] ?? 'gray', 'label' => ucfirst($invoice->status)])
            @if ($invoice->student->isSuspended())
                @include('partials.badge', ['tone' => 'red', 'label' => 'Service suspended'])
            @endif
        </div>
        <p class="mt-1 text-gray-600">
            Transport fee for {{ \Carbon\Carbon::createFromFormat('!Y-m', $invoice->billing_month)->format('F Y') }}
            · {{ $invoice->student->route?->name }}
        </p>

        <dl class="mt-4 grid grid-cols-2 gap-4 text-sm sm:grid-cols-4">
            <div><dt class="text-gray-500">Amount</dt><dd class="text-lg font-semibold tabular-nums">{{ $money($invoice->amount) }}</dd></div>
            <div><dt class="text-gray-500">Paid</dt><dd class="text-lg font-semibold tabular-nums text-green-700">{{ $money($invoice->amountPaid()) }}</dd></div>
            <div><dt class="text-gray-500">Balance</dt><dd class="text-lg font-semibold tabular-nums {{ $balance > 0 ? 'text-red-700' : '' }}">{{ $money($balance) }}</dd></div>
            <div>
                <dt class="text-gray-500">Due</dt>
                <dd class="text-lg font-semibold">{{ $invoice->due_date->format('j M Y') }}</dd>
                @if ($daysOverdue > 0)
                    <dd class="text-xs text-red-700">{{ $daysOverdue }} day(s) overdue</dd>
                @endif
            </div>
        </dl>

        @if ($balance > 0 && $daysOverdue > 0 && ! $invoice->student->isSuspended())
            <p class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
                @if ($daysOverdue >= $graceDays)
                    This invoice is past the {{ $graceDays }}-day grace period. Service will be suspended at the next daily check.
                @else
                    Service will be suspended if this is still unpaid {{ $graceDays - $daysOverdue }} day(s) from now.
                @endif
            </p>
        @endif

        @if ($isAdmin)
            <p class="mt-4 text-sm text-gray-600">Billed to {{ $invoice->guardian->user?->name }} ({{ $invoice->guardian->user?->phone ?? $invoice->guardian->user?->email }})</p>
        @endif
    </div>

    @if (! $isAdmin && $balance > 0 && ! \App\Services\OnlinePaymentService::available())
        <p class="rounded-xl bg-white p-6 text-sm text-gray-600 shadow">{{ \App\Services\Gateways\PaymentGatewayUnavailable::MESSAGE }}</p>
    @elseif (! $isAdmin && $balance > 0)
        @php
            $sandbox = config('transport.billing.gateway.driver') === 'sandbox';
            $field = 'mt-1 w-full rounded-lg border border-gray-300 px-3 py-2';
            $picked = old('method', 'bkash');
        @endphp
        <section class="rounded-xl bg-white p-6 shadow">
            <h2 class="font-semibold">Pay online</h2>
            @if ($sandbox)
                <p class="mt-2 rounded-lg bg-amber-50 p-3 text-xs text-amber-900">
                    <strong>Test mode:</strong> no real money moves. bKash / Nagad: PIN <code>12345</code>, the code is shown on the next page.
                    Cards: <code>4242 4242 4242 4242</code> works, <code>4000 0000 0000 0002</code> is declined. Any future expiry, any 3-digit security code.
                </p>
            @endif
            <form method="POST" action="{{ route('invoices.pay', $invoice) }}" class="mt-4 space-y-4" id="pay-form" autocomplete="off">
                @csrf
                <input type="hidden" name="request_token" value="{{ \Illuminate\Support\Str::uuid() }}">
                <fieldset class="grid gap-2 sm:grid-cols-3">
                    <legend class="sr-only">Payment method</legend>
                    @foreach (['bkash' => 'bKash', 'nagad' => 'Nagad', 'card' => 'Visa / Mastercard'] as $key => $label)
                        <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-gray-300 px-3 py-2 text-sm has-[:checked]:border-amber-500 has-[:checked]:bg-amber-50">
                            <input type="radio" name="method" value="{{ $key }}" @checked($picked === $key) class="accent-amber-600">
                            <span class="font-medium">{{ $label }}</span>
                        </label>
                    @endforeach
                </fieldset>

                <label class="block text-sm sm:max-w-xs">
                    <span class="font-medium">Amount (BDT)</span>
                    <input type="number" name="amount" step="0.01" min="0.01" max="{{ $balance }}" value="{{ old('amount', $balance) }}" required class="{{ $field }}">
                </label>

                <div data-pay-section="wallet" class="grid gap-4 sm:grid-cols-2">
                    <label class="block text-sm">
                        <span class="font-medium">Your <span data-wallet-name>bKash</span> number</span>
                        <input type="tel" name="mobile" value="{{ old('mobile') }}" placeholder="01XXXXXXXXX" inputmode="numeric" class="{{ $field }}">
                        <span class="mt-1 block text-xs text-gray-500">A confirmation code is sent to this number.</span>
                    </label>
                </div>

                <div data-pay-section="card" class="grid gap-4 sm:grid-cols-2">
                    <label class="block text-sm">
                        <span class="font-medium">Card type</span>
                        <select name="card_type" class="{{ $field }}">
                            <option value="debit" @selected(old('card_type') === 'debit')>Debit card</option>
                            <option value="credit" @selected(old('card_type') === 'credit')>Credit card</option>
                        </select>
                    </label>
                    <label class="block text-sm">
                        <span class="font-medium">Name on card</span>
                        <input type="text" name="card_name" value="{{ old('card_name') }}" autocomplete="cc-name" class="{{ $field }}">
                    </label>
                    <label class="block text-sm sm:col-span-2">
                        <span class="font-medium">Card number</span>
                        <input type="text" name="card_number" inputmode="numeric" autocomplete="cc-number" placeholder="1234 5678 9012 3456" maxlength="23" class="{{ $field }}">
                    </label>
                    <label class="block text-sm">
                        <span class="font-medium">Expiry (MM/YY)</span>
                        <input type="text" name="card_expiry" autocomplete="cc-exp" placeholder="MM/YY" maxlength="7" class="{{ $field }}">
                    </label>
                    <label class="block text-sm">
                        <span class="font-medium">Security code</span>
                        <input type="password" name="card_cvv" inputmode="numeric" autocomplete="cc-csc" maxlength="3" class="{{ $field }}">
                    </label>
                </div>

                <button class="rounded-lg bg-amber-500 px-5 py-2.5 text-sm font-semibold text-gray-900 hover:bg-amber-400">Pay now</button>
            </form>
        </section>
        <script>
            (function () {
                const form = document.getElementById('pay-form');
                const names = { bkash: 'bKash', nagad: 'Nagad' };
                function sync() {
                    const method = form.querySelector('input[name=method]:checked').value;
                    // The "hidden" class, not the attribute: the sections are grids, and display:grid beats the attribute.
                    form.querySelector('[data-pay-section=wallet]').classList.toggle('hidden', method === 'card');
                    form.querySelector('[data-pay-section=card]').classList.toggle('hidden', method !== 'card');
                    form.querySelector('[data-wallet-name]').textContent = names[method] || '';
                }
                form.addEventListener('change', sync);
                sync();
            })();
        </script>
    @endif

    @if ($isAdmin && $balance > 0)
        <section class="rounded-xl bg-white p-6 shadow">
            <h2 class="font-semibold">Record a payment</h2>
            <form method="POST" action="{{ route('payments.store') }}" class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                @csrf
                <input type="hidden" name="invoice_id" value="{{ $invoice->id }}">
                <label class="text-sm">
                    <span class="font-medium">Amount (BDT)</span>
                    <input type="number" name="amount" step="0.01" min="0.01" max="{{ $balance }}" value="{{ old('amount', $balance) }}" required
                           class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
                </label>
                <label class="text-sm">
                    <span class="font-medium">Method</span>
                    <select name="method" required class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
                        @foreach ($methods as $method)
                            <option value="{{ $method }}" @selected(old('method') === $method)>{{ ucfirst($method) }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="text-sm">
                    <span class="font-medium">Transaction ID</span>
                    <input type="text" name="transaction_id" value="{{ old('transaction_id') }}" placeholder="Required except for cash"
                           class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
                </label>
                <label class="text-sm">
                    <span class="font-medium">Paid on</span>
                    <input type="datetime-local" name="paid_at" value="{{ old('paid_at', now()->format('Y-m-d\TH:i')) }}"
                           class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
                </label>
                <div class="flex items-end">
                    <button class="w-full rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">Record payment</button>
                </div>
            </form>
        </section>
    @endif

    <section class="rounded-xl bg-white shadow">
        <h2 class="border-b border-gray-100 px-6 py-4 font-semibold">Payments</h2>
        @if ($invoice->allPayments->isEmpty())
            <p class="px-6 py-6 text-sm text-gray-600">No payments yet.</p>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-100 text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                        <tr>
                            <th class="px-4 py-3">Date</th>
                            <th class="px-4 py-3 text-right">Amount</th>
                            <th class="px-4 py-3">Method</th>
                            <th class="px-4 py-3">Transaction ID</th>
                            @if ($isAdmin)<th class="px-4 py-3">Recorded by</th><th class="px-4 py-3"></th>@endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($invoice->allPayments as $payment)
                            <tr class="{{ $payment->isVoided() ? 'text-gray-400' : '' }}">
                                <td class="px-4 py-3 whitespace-nowrap {{ $payment->isVoided() ? 'line-through' : '' }}">{{ $payment->paid_at->format('j M Y, g:i A') }}</td>
                                <td class="px-4 py-3 text-right tabular-nums {{ $payment->isVoided() ? 'line-through' : '' }}">{{ $money($payment->amount) }}</td>
                                <td class="px-4 py-3">{{ ucfirst($payment->method) }}</td>
                                <td class="px-4 py-3">{{ $payment->transaction_id ?? '—' }}</td>
                                @if ($isAdmin)
                                    <td class="px-4 py-3">{{ $payment->isOnline() ? 'Paid online' : ($payment->recorder?->name ?? 'Former staff member') }}</td>
                                    <td class="px-4 py-3">
                                        @if ($payment->isVoided())
                                            <span class="text-xs">Cancelled {{ $payment->voided_at->format('j M, g:i A') }}@if ($payment->voider) by {{ $payment->voider->name }}@endif: {{ $payment->void_reason }}</span>
                                        @elseif (! $payment->isOnline())
                                            <form method="POST" action="{{ route('payments.void', $payment) }}" class="flex gap-2" onsubmit="return confirm('Cancel this payment?')">
                                                @csrf
                                                <input type="text" name="reason" required minlength="3" maxlength="200" placeholder="Why?" aria-label="Reason for cancelling" class="w-32 rounded-lg border border-gray-300 px-2 py-1 text-xs">
                                                <button class="rounded-lg border border-red-300 px-2 py-1 text-xs font-semibold text-red-700 hover:bg-red-50">Cancel payment</button>
                                            </form>
                                        @else
                                            <span class="text-xs text-gray-500">Refund through the gateway</span>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</div>
@endsection
