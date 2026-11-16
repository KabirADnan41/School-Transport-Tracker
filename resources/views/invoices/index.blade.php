@extends('layouts.app')

@php
    $statusTone = ['unpaid' => 'gray', 'partial' => 'amber', 'paid' => 'green', 'overdue' => 'red'];
    $money = fn ($value) => 'BDT '.number_format((float) $value, 2);
    $billed = $invoices->sum(fn ($i) => (float) $i->amount);
    $collected = $invoices->sum(fn ($i) => (float) $i->paid_total);
@endphp

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-4 rounded-xl bg-white p-6 shadow">
        <div>
            <h1 class="text-2xl font-bold">{{ $isAdmin ? 'Invoices' : 'Transport fees' }}</h1>
            @if ($isAdmin)
                <p class="mt-1 text-gray-600">{{ \Carbon\Carbon::createFromFormat('!Y-m', $month)->format('F Y') }}</p>
            @endif
        </div>

        @if ($isAdmin)
            <div class="flex flex-wrap items-end gap-2">
                <form method="GET" action="{{ route('invoices.index') }}" class="flex items-end gap-2">
                    <label class="text-sm">
                        <span class="sr-only">Month</span>
                        <input type="month" name="month" value="{{ $month }}" class="rounded-lg border border-gray-300 px-3 py-2 text-sm">
                    </label>
                    <button class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium hover:bg-gray-100">Show</button>
                </form>
                <form method="POST" action="{{ route('invoices.store') }}">
                    @csrf
                    <input type="hidden" name="month" value="{{ $month }}">
                    <button class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">Generate invoices for this month</button>
                </form>
                <a href="{{ route('dues.index') }}" class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium hover:bg-gray-100">Dues &amp; suspensions</a>
            </div>
        @endif
    </div>

    @if ($isAdmin)
        <p class="text-sm text-gray-500">Invoices are created automatically on the 1st of each month and are due on day {{ config('transport.billing.due_day') }}.</p>

        <div class="grid gap-4 sm:grid-cols-3">
            <div class="rounded-xl bg-white p-5 shadow">
                <p class="text-sm text-gray-500">Billed</p>
                <p class="mt-1 text-2xl font-bold tabular-nums">{{ $money($billed) }}</p>
                <p class="text-xs text-gray-500">{{ $invoices->count() }} invoice(s)</p>
            </div>
            <div class="rounded-xl bg-white p-5 shadow">
                <p class="text-sm text-gray-500">Collected</p>
                <p class="mt-1 text-2xl font-bold tabular-nums text-green-700">{{ $money($collected) }}</p>
                <p class="text-xs text-gray-500">{{ $invoices->where('status', 'paid')->count() }} paid in full</p>
            </div>
            <div class="rounded-xl bg-white p-5 shadow">
                <p class="text-sm text-gray-500">Outstanding</p>
                <p class="mt-1 text-2xl font-bold tabular-nums text-red-700">{{ $money($billed - $collected) }}</p>
                <p class="text-xs text-gray-500">{{ $invoices->where('status', 'overdue')->count() }} overdue</p>
            </div>
        </div>
    @endif

    @if ($invoices->isEmpty())
        <div class="rounded-xl border border-dashed border-gray-300 bg-white p-10 text-center text-gray-600">
            No invoices {{ $isAdmin ? 'for this month yet' : 'yet' }}.
        </div>
    @else
        <div class="overflow-x-auto rounded-xl bg-white shadow">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                    <tr>
                        <th class="px-4 py-3">Student</th>
                        @if ($isAdmin)
                            <th class="px-4 py-3">Route</th>
                            <th class="px-4 py-3">Guardian</th>
                        @else
                            <th class="px-4 py-3">Month</th>
                        @endif
                        <th class="px-4 py-3 text-right">Amount</th>
                        <th class="px-4 py-3 text-right">Paid</th>
                        <th class="px-4 py-3 text-right">Balance</th>
                        <th class="px-4 py-3">Due</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3"><span class="sr-only">Open</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($invoices as $invoice)
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-3 font-medium">{{ $invoice->student->name }}</td>
                            @if ($isAdmin)
                                <td class="px-4 py-3">{{ $invoice->student->route?->name }}</td>
                                <td class="px-4 py-3">{{ $invoice->guardian->user?->name }}</td>
                            @else
                                <td class="px-4 py-3">{{ \Carbon\Carbon::createFromFormat('!Y-m', $invoice->billing_month)->format('F Y') }}</td>
                            @endif
                            <td class="px-4 py-3 text-right tabular-nums">{{ $money($invoice->amount) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums">{{ $money($invoice->paid_total) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums">{{ $money(max(0, $invoice->amount - $invoice->paid_total)) }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $invoice->due_date->format('j M Y') }}</td>
                            <td class="px-4 py-3">@include('partials.badge', ['tone' => $statusTone[$invoice->status] ?? 'gray', 'label' => ucfirst($invoice->status)])</td>
                            <td class="px-4 py-3 text-right"><a href="{{ route('invoices.show', $invoice) }}" class="font-medium text-amber-700 hover:underline">Open</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
