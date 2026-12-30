<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BillingService
{
    public function __construct(private NotificationService $notifier) {}

    /**
     * Create one invoice per riding student for the month ("YYYY-MM").
     * Safe to run more than once: students already billed are skipped.
     * A due date that has already passed is replaced by one a few days ahead, unless $keepPastDueDate
     * (only the demo seeder, which builds an overdue history, asks for that).
     *
     * @return array{created: list<Invoice>, skipped: list<string>}
     */
    public function generateMonthlyInvoices(int $providerId, string $month, bool $keepPastDueDate = false): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw ValidationException::withMessages(['month' => 'The month must look like 2026-11.']);
        }

        // Only this month, or last month to catch up. A typo such as 2020-01 would otherwise bill everyone for
        // fees that are years overdue and suspend them all at the next nightly check.
        $thisMonth = CarbonImmutable::now()->startOfMonth();
        $allowed = [$thisMonth->format('Y-m'), $thisMonth->subMonth()->format('Y-m')];

        if (! in_array($month, $allowed, true)) {
            throw ValidationException::withMessages(['month' => "Fees can only be billed for {$allowed[0]} (this month) or {$allowed[1]} (last month)."]);
        }

        $start = CarbonImmutable::createFromFormat('!Y-m', $month);
        $dueDate = $start->day(min(config('transport.billing.due_day'), $start->daysInMonth));

        // Billing last month after its due day has passed: a due date in the past would suspend every family at the
        // next nightly check, before they had seen the invoice. Give them a normal chance to pay first.
        if (! $keepPastDueDate && $dueDate->lessThan($today = CarbonImmutable::today())) {
            $dueDate = $today->addDays((int) config('transport.billing.catch_up_days'));
        }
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

            $this->notifier->send($this->notifier->guardianUsersOf([$student]), 'invoice', "Transport fee for {$start->format('F Y')}",
                "An invoice of BDT {$invoice->amount} for {$student->name} is due on {$dueDate->format('j M Y')}.", $student->id);

            $result['created'][] = $invoice;
        }

        return $result;
    }

    /**
     * Record a full or partial payment and update the invoice status.
     * Paying off the last overdue invoice lifts a suspension straight away.
     *
     * @param  array{amount: numeric, method: string, source?: string, transaction_id?: ?string, paid_at?: mixed}  $data
     */
    public function recordPayment(Invoice $invoice, array $data, ?User $recordedBy = null): Payment
    {
        try {
            return $this->recordPaymentNow($invoice, $data, $recordedBy);
        } catch (UniqueConstraintViolationException) {
            // Another request recorded the same bKash / card transaction at the same moment.
            throw ValidationException::withMessages(['transaction_id' => 'That transaction ID has already been recorded against an invoice.']);
        }
    }

    private function recordPaymentNow(Invoice $invoice, array $data, ?User $recordedBy): Payment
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

            $transactionId = $this->checkedTransactionId($invoice, $data['method'], $data['transaction_id'] ?? null);

            $payment = $invoice->payments()->create([
                'recorded_by' => $recordedBy?->id,
                'amount' => $amount,
                'method' => $data['method'],
                'source' => $data['source'] ?? Payment::SOURCE_OFFICE,
                'transaction_id' => $transactionId,
                'transaction_key' => $transactionId === null ? null : mb_strtolower($transactionId),
                'paid_at' => $data['paid_at'] ?? now(),
            ]);

            $invoice->update(['status' => $invoice->computeStatus()]);

            $student = $invoice->student;

            if ($student->isSuspended() && ! $student->isSuspendedByHand() && ! $this->hasSuspendableDebt($student)) {
                $student->liftSuspension();
                $this->notifyGuardians($student, 'service_restored', 'Transport service restored',
                    "Thank you for your payment. Transport service for {$student->name} has been restored.");
            }

            $this->clearPaidNotices($student);

            return $payment;
        });
    }

    /**
     * Cancel a payment that was entered by mistake. It stays on the invoice as
     * history but no longer counts, and its transaction ID can be entered
     * again. Online payments cannot be voided here: the money is on the
     * gateway and has to be refunded there.
     */
    public function voidPayment(Payment $payment, User $by, string $reason): Payment
    {
        return DB::transaction(function () use ($payment, $by, $reason) {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($payment->invoice_id);
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($payment->isVoided()) {
                throw ValidationException::withMessages(['payment' => 'This payment is already voided.']);
            }

            if ($payment->isOnline()) {
                throw ValidationException::withMessages(['payment' => 'An online payment cannot be voided here. Refund it through the payment gateway.']);
            }

            $payment->update([
                'voided_at' => now(),
                'voided_by' => $by->id,
                'void_reason' => $reason,
                'transaction_key' => null,
            ]);

            $invoice->update(['status' => $invoice->computeStatus()]);

            $this->notifyGuardians($invoice->student, 'payment_voided', 'A payment was cancelled',
                "The BDT {$payment->amount} payment recorded for {$invoice->student->name} was cancelled: {$reason}. The balance is now BDT ".number_format((float) $invoice->balance(), 2).'.');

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
                if ($student->isSuspendedByHand()) {
                    return; // suspended by the office for another reason: not ours to lift
                }

                $owing = $student->invoices->filter(fn (Invoice $i) => $i->isOverdueByDays($graceDays, $today));

                if ($owing->isNotEmpty() && ! $student->isSuspended()) {
                    $student->suspendService();
                    $total = number_format($owing->sum(fn (Invoice $i) => (float) $i->balance()), 2);
                    $months = $owing->pluck('billing_month')->implode(', ');
                    $this->notifyGuardians($student, 'service_suspended', 'Transport service suspended',
                        "Transport for {$student->name} is suspended because BDT {$total} ({$months}) is {$graceDays} or more days overdue. Service resumes as soon as the dues are paid.");
                    $result['suspended'][] = $student->name;
                } elseif ($owing->isEmpty() && $student->isSuspended()) {
                    $student->liftSuspension();
                    $this->notifyGuardians($student, 'service_restored', 'Transport service restored',
                        "Transport service for {$student->name} has been restored.");
                    $this->clearPaidNotices($student);
                    $result['restored'][] = $student->name;
                }
            });

        return $result;
    }

    /**
     * Cash has no transaction ID. Every other method must give one, and an ID
     * can only be used once by a provider, so a bKash payment cannot be counted
     * against two invoices.
     */
    private function checkedTransactionId(Invoice $invoice, string $method, ?string $transactionId): ?string
    {
        if ($method === 'cash') {
            return null;
        }

        $transactionId = trim((string) $transactionId);

        if ($transactionId === '') {
            throw ValidationException::withMessages(['transaction_id' => 'Enter the '.config('transport.billing.method_labels.'.$method, ucfirst($method)).' transaction ID.']);
        }

        $used = Payment::query()->where('transaction_key', mb_strtolower($transactionId))->exists();

        if ($used) {
            throw ValidationException::withMessages(['transaction_id' => "Transaction ID {$transactionId} has already been recorded against an invoice."]);
        }

        return $transactionId;
    }

    /**
     * Remind guardians about invoices that are still unpaid. Each invoice moves
     * through stages: a few days before the due date, on it, a few days after, and a
     * final warning the day before service would be suspended. A reminder is
     * sent once per stage, the first time the daily job sees the invoice at or
     * past it, so a day the job missed is made up the next day instead of being
     * lost. Nothing is sent for a paid invoice, a suspended child, or once the
     * grace period is over (the suspension notice takes over).
     *
     * @return int reminders sent
     */
    public function sendDueReminders(int $providerId, ?CarbonInterface $today = null): int
    {
        $today = CarbonImmutable::instance($today ?? now())->startOfDay();
        $graceDays = (int) config('transport.billing.suspend_after_days');
        $stages = collect([...config('transport.billing.reminder_days'), $graceDays - 1])->unique()->sort()->values();
        $sent = 0;

        $invoices = Invoice::query()
            ->where('provider_id', $providerId)
            ->outstanding()
            ->whereHas('student', fn ($q) => $q->where('status', Student::STATUS_ACTIVE))
            ->with(['student.guardians.user'])
            ->get();

        foreach ($invoices as $invoice) {
            $late = (int) $invoice->due_date->startOfDay()->diffInDays($today, false); // negative = not due yet
            $stage = $stages->filter(fn (int $s) => $s <= $late)->max();

            if ($late >= $graceDays || $stage === null || (float) $invoice->balance() <= 0) {
                continue;
            }

            if ($invoice->reminded_stage !== null && $invoice->reminded_stage >= $stage) {
                continue; // this stage was already sent
            }

            $recipients = $this->notifier->guardianUsersOf([$invoice->student]);

            if ($recipients->isEmpty()) {
                continue;
            }

            $month = CarbonImmutable::createFromFormat('!Y-m', $invoice->billing_month)->format('F Y');
            $amount = 'BDT '.number_format((float) $invoice->balance(), 2);
            $name = $invoice->student->name;

            [$title, $body] = match (true) {
                $stage === $graceDays - 1 => ["Final reminder: {$month} transport fee for {$name}",
                    "{$amount} for {$name} is {$late} days overdue. Transport will be suspended tomorrow unless it is paid."],
                $late < 0 => ["{$month} transport fee for {$name} is due soon",
                    "{$amount} for {$name} is due on {$invoice->due_date->format('j M Y')} (in ".abs($late).' '.str('day')->plural(abs($late)).').'],
                $late === 0 => ["{$month} transport fee for {$name} is due today",
                    "{$amount} for {$name} is due today."],
                default => ["{$month} transport fee for {$name} is overdue",
                    "{$amount} for {$name} is {$late} ".str('day')->plural($late)." overdue. Service is suspended once it is {$graceDays} days overdue."],
            };

            $sent += $this->notifier->send($recipients, 'payment_reminder', $title, $body, $invoice->student_id);
            $invoice->update(['reminded_stage' => $stage]);
        }

        return $sent;
    }

    /**
     * Take the old billing notices off a guardian's list once they are settled: the suspension
     * notice when service is back, and the invoice and reminder notices when nothing is owed.
     * The "service restored" and receipt notices stay as confirmation.
     */
    private function clearPaidNotices(Student $student): void
    {
        $student->refresh();

        if (! $student->isSuspended()) {
            Notification::query()->where('student_id', $student->id)->where('type', 'service_suspended')->delete();
        }

        if (! $student->invoices()->outstanding()->exists()) {
            Notification::query()->where('student_id', $student->id)->whereIn('type', ['payment_reminder', 'invoice'])->delete();
        }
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
        $this->notifier->send($this->notifier->guardianUsersOf([$student]), $type, $title, $body, $student->id);
    }
}
