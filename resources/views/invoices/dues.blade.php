@extends('layouts.app')

@php
    $money = fn ($value) => 'BDT '.number_format((float) $value, 2);
@endphp

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-4 rounded-xl bg-white p-6 shadow">
        <div>
            <h1 class="text-2xl font-bold">Dues &amp; suspensions</h1>
            <p class="mt-1 text-gray-600">
                Service is suspended automatically when an invoice is more than {{ $graceDays }} days overdue, and restored as soon as it is paid.
                The check runs every day at 7:00 AM.
            </p>
        </div>
        <form method="POST" action="{{ route('dues.enforce') }}">
            @csrf
            <button class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-semibold text-gray-900 hover:bg-amber-400">Run suspension check now</button>
        </form>
    </div>

    <section class="rounded-xl bg-white shadow">
        <h2 class="border-b border-gray-100 px-6 py-4 font-semibold">Overdue invoices <span class="text-gray-500">({{ $overdue->count() }})</span></h2>
        @if ($overdue->isEmpty())
            <p class="px-6 py-6 text-sm text-gray-600">Nothing overdue.</p>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-100 text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                        <tr>
                            <th class="px-4 py-3">Student</th>
                            <th class="px-4 py-3">Guardian</th>
                            <th class="px-4 py-3">Month</th>
                            <th class="px-4 py-3 text-right">Balance</th>
                            <th class="px-4 py-3 text-right">Days overdue</th>
                            <th class="px-4 py-3">Service</th>
                            <th class="px-4 py-3"><span class="sr-only">Open</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($overdue as $invoice)
                            @php $days = $invoice->daysOverdue(); @endphp
                            <tr class="hover:bg-gray-50">
                                <td class="px-4 py-3 font-medium">{{ $invoice->student->name }}</td>
                                <td class="px-4 py-3">
                                    {{ $invoice->guardian->user?->name }}
                                    <span class="block text-xs text-gray-500">{{ $invoice->guardian->user?->phone }}</span>
                                </td>
                                <td class="px-4 py-3">{{ \Carbon\Carbon::createFromFormat('!Y-m', $invoice->billing_month)->format('M Y') }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ $money(max(0, $invoice->amount - $invoice->paid_total)) }}</td>
                                <td class="px-4 py-3 text-right tabular-nums {{ $days >= $graceDays ? 'font-semibold text-red-700' : '' }}">{{ $days }}</td>
                                <td class="px-4 py-3">
                                    @if ($invoice->student->isSuspended())
                                        @include('partials.badge', ['tone' => 'red', 'label' => 'Suspended'])
                                    @elseif ($days >= $graceDays)
                                        @include('partials.badge', ['tone' => 'orange', 'label' => 'Due for suspension'])
                                    @else
                                        @include('partials.badge', ['tone' => 'amber', 'label' => 'Suspends in '.($graceDays - $days).' day(s)'])
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-right"><a href="{{ route('invoices.show', $invoice) }}" class="font-medium text-amber-700 hover:underline">Collect</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section class="rounded-xl bg-white p-6 shadow">
        <h2 class="font-semibold">Suspended students <span class="text-gray-500">({{ $suspended->count() }})</span></h2>
        @if ($suspended->isEmpty())
            <p class="mt-2 text-sm text-gray-600">No students are suspended.</p>
        @else
            <ul class="mt-3 divide-y divide-gray-100 text-sm">
                @foreach ($suspended as $student)
                    <li class="flex items-center justify-between py-2">
                        <span class="font-medium">{{ $student->name }}
                            @if ($student->isSuspendedByHand())
                                <span class="ml-1 text-xs font-normal text-gray-500">(suspended by hand: lift it on the student's page)</span>
                            @endif
                        </span>
                        <span class="text-gray-500">{{ $student->route?->name }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
@endsection
