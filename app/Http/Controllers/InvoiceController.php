<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\User;
use App\Services\BillingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class InvoiceController extends Controller
{
    public function __construct(private BillingService $billing) {}

    public function index(Request $request): View
    {
        $user = $request->user();

        if ($user->hasRole(User::ROLE_GUARDIAN)) {
            $invoices = Invoice::query()
                ->where('guardian_id', $user->guardian?->id ?? 0)
                ->with('student')
                ->withSum('payments as paid_total', 'amount')
                ->orderByDesc('billing_month')
                ->get();

            return view('invoices.index', ['invoices' => $invoices, 'month' => null, 'isAdmin' => false]);
        }

        abort_unless($user->hasRole(User::ROLE_ADMIN), 403);

        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $request->query('month'))
            ? $request->query('month')
            : now()->format('Y-m');

        $invoices = Invoice::query()
            ->where('provider_id', $user->provider_id)
            ->where('billing_month', $month)
            ->with(['student.route', 'guardian.user'])
            ->withSum('payments as paid_total', 'amount')
            ->get()
            ->sortBy('student.name');

        return view('invoices.index', ['invoices' => $invoices, 'month' => $month, 'isAdmin' => true]);
    }

    /** Generate the month's invoices (admin). */
    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->hasRole(User::ROLE_ADMIN), 403);

        $data = $request->validate(['month' => ['required', 'date_format:Y-m']]);
        $result = $this->billing->generateMonthlyInvoices($request->user()->provider_id, $data['month']);

        return redirect()
            ->route('invoices.index', ['month' => $data['month']])
            ->with('status', count($result['created'])." invoice(s) created for {$data['month']}.")
            ->with('details', $result['skipped']);
    }

    public function show(Request $request, Invoice $invoice): View
    {
        $user = $request->user();
        $isAdmin = $user->hasRole(User::ROLE_ADMIN) && $invoice->provider_id === $user->provider_id;
        $isOwner = $user->hasRole(User::ROLE_GUARDIAN) && $invoice->guardian_id === $user->guardian?->id;
        abort_unless($isAdmin || $isOwner, 404);

        $invoice->load(['student.route', 'guardian.user', 'payments.recorder']);

        return view('invoices.show', [
            'invoice' => $invoice,
            'isAdmin' => $isAdmin,
            'methods' => config('transport.billing.payment_methods'),
        ]);
    }
}
