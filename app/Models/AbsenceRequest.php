<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** SRS F12: a guardian's notice that a child will not ride on a date or date range. */
class AbsenceRequest extends Model
{
    // A request needs no approval: it counts as soon as it is made, until the guardian cancels it.
    public const STATUS_ACTIVE = 'active';
    public const STATUS_CANCELLED = 'cancelled';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date'];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function guardian(): BelongsTo
    {
        return $this->belongsTo(Guardian::class);
    }

    /** Active requests that cover the given day. */
    public function scopeEffectiveOn(Builder $query, CarbonInterface $date): void
    {
        $query->where('status', self::STATUS_ACTIVE)
            ->whereDate('start_date', '<=', $date->toDateString())
            ->whereDate('end_date', '>=', $date->toDateString());
    }

    /** The last moment an absence starting on this day can be added or cancelled. */
    public static function cutoffFor(CarbonInterface $startDate): CarbonImmutable
    {
        return CarbonImmutable::parse($startDate->toDateString().' '.config('absence.cutoff_time'));
    }

    public function canBeCancelled(): bool
    {
        return $this->status === self::STATUS_ACTIVE && now()->lt(self::cutoffFor($this->start_date));
    }
}
