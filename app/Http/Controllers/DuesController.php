<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Student;
use App\Models\User;
use App\Services\BillingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DuesController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user->hasRole(User::ROLE_ADMIN), 403);

        $overdue = Invoice::query()
            ->where('provider_id', $user->provider_id)
            ->outstanding()
            ->whereDate('due_date', '<', today()->toDateString())
            ->with(['student', 'guardian.user'])
            ->withSum('payments as paid_total', 'amount')
            ->get()
            ->sortByDesc(fn (Invoice $invoice) => $invoice->daysOverdue());

        $suspended = Student::query()
            ->where('provider_id', $user->provider_id)
            ->where('status', Student::STATUS_SUSPENDED)
            ->with('route')
            ->orderBy('name')
            ->get();

        return view('invoices.dues', [
            'overdue' => $overdue,
            'suspended' => $suspended,
            'graceDays' => config('transport.billing.suspend_after_days'),
        ]);
    }

    public function enforce(Request $request, BillingService $billing): RedirectResponse
    {
        abort_unless($request->user()->hasRole(User::ROLE_ADMIN), 403);

        $result = $billing->enforceOverdueSuspensions($request->user()->provider_id);

        $details = [
            ...array_map(fn ($name) => "Suspended: {$name}", $result['suspended']),
            ...array_map(fn ($name) => "Restored: {$name}", $result['restored']),
        ];

        return back()
            ->with('status', sprintf('Check complete: %d invoice(s) marked overdue, %d suspended, %d restored.',
                $result['marked_overdue'], count($result['suspended']), count($result['restored'])))
            ->with('details', $details);
    }
}
