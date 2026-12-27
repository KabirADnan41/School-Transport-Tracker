@php
    $grace = (int) config('transport.billing.suspend_after_days');
@endphp

@if ($dues->isNotEmpty())
    <div class="mb-4 space-y-2" role="region" aria-label="Unpaid transport fees">
        @foreach ($dues as $due)
            @php
                $late = $due->daysOverdue();
                $daysToDue = (int) now()->startOfDay()->diffInDays($due->due_date->startOfDay(), false);
                $suspended = $due->student->isSuspended();
                $month = \Carbon\Carbon::createFromFormat('!Y-m', $due->billing_month)->format('F Y');
                $amount = 'BDT '.number_format((float) $due->balance(), 2);

                if ($suspended) {
                    $tone = 'border-red-300 bg-red-50 text-red-900';
                    $text = "Transport for {$due->student->name} is suspended. Pay {$amount} ({$month}) to restore it.";
                } elseif ($late >= $grace - 1) {
                    $tone = 'border-red-300 bg-red-50 text-red-900';
                    $text = "Final reminder: {$amount} for {$due->student->name} ({$month}) is {$late} days overdue. Transport is suspended once it is {$grace} days overdue.";
                } elseif ($late > 0) {
                    $tone = 'border-amber-300 bg-amber-50 text-amber-900';
                    $text = "{$amount} for {$due->student->name} ({$month}) is {$late} ".str('day')->plural($late).' overdue. Transport is suspended after '.($grace - $late).' more '.str('day')->plural($grace - $late).'.';
                } elseif ($daysToDue === 0) {
                    $tone = 'border-amber-300 bg-amber-50 text-amber-900';
                    $text = "{$amount} for {$due->student->name} ({$month}) is due today.";
                } else {
                    $tone = 'border-blue-200 bg-blue-50 text-blue-900';
                    $text = "{$amount} for {$due->student->name} ({$month}) is due on {$due->due_date->format('j M Y')}.";
                }
            @endphp
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border p-3 text-sm {{ $tone }}">
                <p><span aria-hidden="true">💳</span> {{ $text }}</p>
                @unless (request()->routeIs('invoices.show') && request()->route('invoice')?->is($due))
                    <a href="{{ route('invoices.show', $due) }}" class="rounded-lg bg-gray-900 px-3 py-1.5 font-semibold text-amber-300 hover:bg-gray-800">{{ \App\Services\OnlinePaymentService::available() ? 'Pay now' : 'View invoice' }}</a>
                @endunless
            </div>
        @endforeach
    </div>
@endif
