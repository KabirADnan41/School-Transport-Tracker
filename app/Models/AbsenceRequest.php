<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * SRS F12: a child's planned absence, for start_date to end_date inclusive.
 *
 * The SRS has no approval step, so a request takes effect as soon as it is saved. Only two
 * status values are used: "active" and "cancelled". The column's "pending" default (and the
 * migration's approved/rejected comment) are never written.
 *
 * "Is this child absent on date X" must always be asked through effectiveOn().
 */
class AbsenceRequest extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_CANCELLED = 'cancelled';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function guardian(): BelongsTo
    {
        return $this->belongsTo(Guardian::class);
    }

    /** Active requests that share at least one day with the range. */
    public function scopeOverlapping(Builder $query, CarbonInterface|string $start, CarbonInterface|string $end): void
    {
        $query->where('status', self::STATUS_ACTIVE)
            ->whereDate('start_date', '<=', $end)
            ->whereDate('end_date', '>=', $start);
    }

    /** Active requests covering this date: the one definition of "absent on date". */
    public function scopeEffectiveOn(Builder $query, CarbonInterface|string $date): void
    {
        $query->overlapping($date, $date);
    }

    /** The last moment (exclusive) to add or cancel an absence for this day, in the app timezone. */
    public static function cutoffFor(CarbonInterface $day): CarbonImmutable
    {
        return CarbonImmutable::parse(
            $day->toDateString().' '.config('transport.absence.cutoff_time'),
            config('app.timezone'),
        );
    }

    public function isCancellable(): bool
    {
        return $this->status === self::STATUS_ACTIVE && now()->lt(self::cutoffFor($this->start_date));
    }
}
