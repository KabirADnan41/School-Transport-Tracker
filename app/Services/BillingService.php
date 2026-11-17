<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BillingService
{
    public function __construct(private NotificationService $notifier) {}

    /**
     * Create one invoice per riding student for the month ("YYYY-MM").
     * Safe to run more than once: students already billed are skipped.
     *
     * @return array{created: list<Invoice>, skipped: list<string>}
     */
    public function generateMonthlyInvoices(int $providerId, string $month): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw ValidationException::withMessages(['month' => 'The month must look like 2026-11.']);
        }

        $start = CarbonImmutable::createFromFormat('!Y-m', $month);
        $dueDate = $start->day(min(config('transport.billing.due_day'), $start->daysInMonth));
        $result = ['created' => [], 'skipped' => []];

        $students = Student::query()
            ->where('provider_id', $providerId)
            ->where('status', '!=', Student::STATUS_INACTIVE)
            ->whereNotNull('route_id')
            ->with(['route', 'guardians.user'])
            ->orderBy('name')
            ->get();

        foreach ($students as $student) {
            if (Invoice::query()->where('student_id', $student->id)->where('billing_month', $month)->exists()) {
                $result['skipped'][] = "{$student->name}: already invoiced for {$month}.";
                continue;
            }

            if ($student->isSuspended()) {
                $result['skipped'][] = "{$student->name}: service is suspended, so no new fee is charged.";
                continue;
            }

            $guardian = $student->guardians->first();

            if (! $guardian) {
                $result['skipped'][] = "{$student->name}: no guardian is linked to bill.";
                continue;
            }

            if ((float) $student->route->monthly_fee <= 0) {
                $result['skipped'][] = "{$student->name}: {$student->route->name} has no monthly fee.";
                continue;
            }

            $invoice = Invoice::create([
                'provider_id' => $providerId,
                'student_id' => $student->id,
                'guardian_id' => $guardian->id,
                'billing_month' => $month,
                'amount' => $student->route->monthly_fee,
                'due_date' => $dueDate,
                'status' => Invoice::STATUS_UNPAID,
            ]);

            $this->notifier->send([$guardian->user], 'invoice', "Transport fee for {$start->format('F Y')}",
                "An invoice of BDT {$invoice->amount} for {$student->name} is due on {$dueDate->format('j M Y')}.");

            $result['created'][] = $invoice;
        }

        return $result;
    }

    /**
     * Record a full or partial payment and update the invoice status.
     * Paying off the last overdue invoice lifts a suspension straight away.
     *
     * @param  array{amount: numeric, method: string, transaction_id?: ?string, paid_at?: mixed}  $data
     */
    public function recordPayment(Invoice $invoice, array $data, ?User $recordedBy = null): Payment
    {
        return DB::transaction(function () use ($invoice, $data, $recordedBy) {
            // Lock the row so two cashiers cannot over-collect the same invoice.
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $amount = round((float) $data['amount'], 2);
            $balance = (float) $invoice->balance();

            if ($balance <= 0) {
                throw ValidationException::withMessages(['amount' => 'This invoice is already fully paid.']);
            }

            if ($amount <= 0 || $amount > $balance) {
                throw ValidationException::withMessages(['amount' => 'Enter an amount between 0.01 and the balance of BDT '.number_format($balance, 2).'.']);
            }

            $payment = $invoice->payments()->create([
                'recorded_by' => $recordedBy?->id,
                'amount' => $amount,
                'method' => $data['method'],
                'transaction_id' => $data['transaction_id'] ?? null,
                'paid_at' => $data['paid_at'] ?? now(),
            ]);

            $invoice->update(['status' => $invoice->computeStatus()]);

            $student = $invoice->student;

            if ($student->isSuspended() && ! $this->hasSuspendableDebt($student)) {
                $student->liftSuspension();
                $this->notifyGuardians($student, 'service_restored', 'Transport service restored',
                    "Thank you for your payment. Transport service for {$student->name} has been restored.");
            }

            return $payment;
        });
    }

    /**
     * Mark past-due invoices as overdue, suspend students whose oldest unpaid
     * invoice is past the grace period, and restore students who have caught up.
     *
     * @return array{marked_overdue: int, suspended: list<string>, restored: list<string>}
     */
    public function enforceOverdueSuspensions(int $providerId, ?CarbonInterface $today = null): array
    {
        $today = CarbonImmutable::instance($today ?? now())->startOfDay();
        $result = ['marked_overdue' => 0, 'suspended' => [], 'restored' => []];

        Invoice::query()
            ->where('provider_id', $providerId)
            ->outstanding()
            ->get()
            ->each(function (Invoice $invoice) use ($today, &$result) {
                $status = $invoice->computeStatus($today);

                if ($status !== $invoice->status) {
                    $result['marked_overdue'] += $status === Invoice::STATUS_OVERDUE ? 1 : 0;
                    $invoice->update(['status' => $status]);
                }
            });

        $graceDays = config('transport.billing.suspend_after_days');

        Student::query()
            ->where('provider_id', $providerId)
            ->whereIn('status', [Student::STATUS_ACTIVE, Student::STATUS_SUSPENDED])
            ->with('invoices')
            ->get()
            ->each(function (Student $student) use ($today, $graceDays, &$result) {
                $owing = $student->invoices->filter(fn (Invoice $i) => $i->isOverdueByDays($graceDays, $today));

                if ($owing->isNotEmpty() && ! $student->isSuspended()) {
                    $student->suspendService();
                    $total = number_format($owing->sum(fn (Invoice $i) => (float) $i->balance()), 2);
                    $months = $owing->pluck('billing_month')->implode(', ');
                    $this->notifyGuardians($student, 'service_suspended', 'Transport service suspended',
                        "Transport for {$student->name} is suspended because BDT {$total} ({$months}) is more than {$graceDays} days overdue. Service resumes as soon as the dues are paid.");
                    $result['suspended'][] = $student->name;
                } elseif ($owing->isEmpty() && $student->isSuspended()) {
                    $student->liftSuspension();
                    $this->notifyGuardians($student, 'service_restored', 'Transport service restored',
                        "Transport service for {$student->name} has been restored.");
                    $result['restored'][] = $student->name;
                }
            });

        return $result;
    }

    private function hasSuspendableDebt(Student $student): bool
    {
        $graceDays = config('transport.billing.suspend_after_days');

        return $student->invoices()
            ->outstanding()
            ->get()
            ->contains(fn (Invoice $i) => $i->isOverdueByDays($graceDays));
    }

    private function notifyGuardians(Student $student, string $type, string $title, string $body): void
    {
        $this->notifier->send($this->notifier->guardianUsersOf([$student]), $type, $title, $body);
    }
}
