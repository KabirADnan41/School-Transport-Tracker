<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Alert extends Model
{
    use HasFactory;

    public const TYPE_DELAY = 'delay';
    public const TYPE_LATE_START = 'late_start';
    public const TYPE_VEHICLE_UNFIT = 'vehicle_unfit';
    public const TYPE_UNATTENDED_DROP = 'unattended_drop';
    public const TYPE_HEADCOUNT_MISMATCH = 'headcount_mismatch';
    public const TYPE_PIN_LOCK = 'pin_lock';

    /** The only types guardians may see: the others can name another family's child. */
    public const DELAY_TYPES = [self::TYPE_DELAY, self::TYPE_LATE_START];

    public const SEVERITY_MINOR = 'minor';
    public const SEVERITY_MAJOR = 'major';
    public const SEVERITY_CRITICAL = 'critical';

    public const STATUS_OPEN = 'open';
    public const STATUS_ACKNOWLEDGED = 'acknowledged';
    public const STATUS_RESOLVED = 'resolved';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'causes' => 'array',
            'delay_minutes' => 'integer',
            'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class);
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    public function tripStop(): BelongsTo
    {
        return $this->belongsTo(TripStop::class);
    }

    public function boardingEvent(): BelongsTo
    {
        return $this->belongsTo(BoardingEvent::class);
    }

    public static function severityFor(int $delayMinutes): string
    {
        return match (true) {
            $delayMinutes >= config('transport.delay.critical_minutes') => self::SEVERITY_CRITICAL,
            $delayMinutes >= config('transport.delay.major_minutes') => self::SEVERITY_MAJOR,
            default => self::SEVERITY_MINOR,
        };
    }

    /** Why this alert cannot be resolved by hand yet, or null when it can. */
    public function heldOpenReason(): ?string
    {
        return match (true) {
            // Closing either by hand would look like the matter had been settled.
            $this->type === self::TYPE_UNATTENDED_DROP && $this->boardingEvent?->isUnattendedOpen() => 'The child has not been handed over yet. This alert closes when the handover is recorded.',
            $this->type === self::TYPE_PIN_LOCK && $this->boardingEvent?->student->guardians->contains('pin_locked', true) => 'Handover is still locked. This alert closes when the lock is cleared on the Handover page.',
            default => null,
        };
    }

    public function acknowledge(): void
    {
        if ($this->status === self::STATUS_OPEN) {
            $this->update(['status' => self::STATUS_ACKNOWLEDGED, 'acknowledged_at' => now()]);
        }
    }

    public function resolve(): void
    {
        if ($this->status !== self::STATUS_RESOLVED) {
            $this->update([
                'status' => self::STATUS_RESOLVED,
                'acknowledged_at' => $this->acknowledged_at ?? now(),
                'resolved_at' => now(),
            ]);
        }
    }
}
