<?php

namespace App\Services;

use App\Models\AbsenceRequest;
use App\Models\Guardian;
use App\Models\Student;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * SRS F12: rules for planned absences. The caller must already have checked that the
 * student is linked to the guardian.
 */
class AbsenceService
{
    /**
     * @throws ValidationException when the dates are past the cut-off, too long, or overlap
     */
    public function report(Guardian $guardian, Student $student, string $start, string $end, ?string $reason): AbsenceRequest
    {
        $from = CarbonImmutable::parse($start);
        $to = CarbonImmutable::parse($end);
        $maxDays = (int) config('transport.absence.max_days');

        if (now()->gte(AbsenceRequest::cutoffFor($from))) {
            $time = config('transport.absence.cutoff_time');

            throw ValidationException::withMessages([
                'start_date' => "An absence must be reported before {$time} on its first day. Choose a later date.",
            ]);
        }

        if ($from->diffInDays($to) + 1 > $maxDays) {
            throw ValidationException::withMessages([
                'end_date' => "One request can cover at most {$maxDays} days.",
            ]);
        }

        return DB::transaction(function () use ($guardian, $student, $from, $to, $reason) {
            // Serialises requests for one child, so two submissions cannot both pass the overlap check.
            Student::query()->lockForUpdate()->findOrFail($student->id);

            if (AbsenceRequest::query()->where('student_id', $student->id)->overlapping($from, $to)->exists()) {
                throw ValidationException::withMessages([
                    'start_date' => "{$student->name} already has an absence covering some of these dates.",
                ]);
            }

            return AbsenceRequest::create([
                'student_id' => $student->id,
                'guardian_id' => $guardian->id,
                'start_date' => $from,
                'end_date' => $to,
                'reason' => $reason,
                'status' => AbsenceRequest::STATUS_ACTIVE,
            ]);
        });
    }

    /**
     * @throws DomainException when the request is already cancelled or past its cut-off
     */
    public function cancel(AbsenceRequest $absence): void
    {
        DB::transaction(function () use ($absence) {
            $locked = AbsenceRequest::query()->lockForUpdate()->findOrFail($absence->id);

            if (! $locked->isCancellable()) {
                throw new DomainException($locked->status === AbsenceRequest::STATUS_CANCELLED
                    ? 'This absence is already cancelled.'
                    : 'The cut-off for cancelling this absence has passed.');
            }

            $locked->update(['status' => AbsenceRequest::STATUS_CANCELLED]);
        });
    }
}
