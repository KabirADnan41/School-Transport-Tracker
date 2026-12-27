<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Invoice extends Model
{
    use HasFactory;

    public const STATUS_UNPAID = 'unpaid';
    public const STATUS_PARTIAL = 'partial';
    public const STATUS_PAID = 'paid';
    public const STATUS_OVERDUE = 'overdue';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'due_date' => 'date',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function guardian(): BelongsTo
    {
        return $this->belongsTo(Guardian::class);
    }

    /** Payments that count: voided ones are left out of every total. */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->whereNull('voided_at')->latest('paid_at');
    }

    /** Every payment ever entered, voided ones included (for the history on the invoice page). */
    public function allPayments(): HasMany
    {
        return $this->hasMany(Payment::class)->latest('paid_at')->latest('id');
    }

    /** Invoices of the children this guardian is linked to (not only the ones billed to them). */
    public function scopeForGuardian(Builder $query, ?Guardian $guardian): void
    {
        $query->whereIn('student_id', DB::table('guardian_student')->where('guardian_id', $guardian?->id ?? 0)->select('student_id'));
    }

    public function isPayableBy(User $user): bool
    {
        return $user->hasRole(User::ROLE_GUARDIAN)
            && $user->guardian !== null
            && DB::table('guardian_student')->where('guardian_id', $user->guardian->id)->where('student_id', $this->student_id)->exists();
    }

    /** Invoices with money still owed. */
    public function scopeOutstanding(Builder $query): void
    {
        $query->where('status', '!=', self::STATUS_PAID);
    }

    public function amountPaid(): string
    {
        return number_format((float) $this->payments()->sum('amount'), 2, '.', '');
    }

    public function balance(): string
    {
        return number_format(max(0, (float) $this->amount - (float) $this->amountPaid()), 2, '.', '');
    }

    public function daysOverdue(?CarbonInterface $today = null): int
    {
        $today = ($today ?? now())->copy()->startOfDay();

        return $this->status === self::STATUS_PAID || $this->due_date->greaterThanOrEqualTo($today)
            ? 0
            : (int) $this->due_date->diffInDays($today);
    }

    public function isOverdueByDays(int $days, ?CarbonInterface $today = null): bool
    {
        return $this->status !== self::STATUS_PAID && $this->daysOverdue($today) >= $days;
    }

    /** Work out the status from payments and the due date. */
    public function computeStatus(?CarbonInterface $today = null): string
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $paid = (float) $this->amountPaid();

        return match (true) {
            $paid >= (float) $this->amount => self::STATUS_PAID,
            $this->due_date->lessThan($today) => self::STATUS_OVERDUE,
            $paid > 0 => self::STATUS_PARTIAL,
            default => self::STATUS_UNPAID,
        };
    }
}
