<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BoardingEvent extends Model
{
    use HasFactory;

    public const BOARDING_PENDING = 'pending';
    public const BOARDING_BOARDED = 'boarded';
    public const BOARDING_ABSENT = 'absent';
    public const BOARDING_NO_SHOW = 'no_show';

    /** What an attendant can mark a child as (F11), with the label shown to people. */
    public const BOARDING_MARKS = [
        self::BOARDING_BOARDED => 'Boarded',
        self::BOARDING_ABSENT => 'Absent',
        self::BOARDING_NO_SHOW => 'No-show',
    ];

    public const HANDOVER_PENDING = 'pending';
    public const HANDOVER_VERIFIED = 'verified';
    public const HANDOVER_UNATTENDED = 'unattended';

    /** How the child was released (F14). */
    public const METHOD_PIN = 'pin';
    public const METHOD_PICKUP = 'pickup';
    /** Old records only: a note-only release is no longer possible. */
    public const METHOD_DISPATCHER = 'dispatcher';
    public const METHOD_SCHOOL = 'school';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'boarded_at' => 'datetime',
            'dropped_off_at' => 'datetime',
            'unattended_marked_at' => 'datetime',
        ];
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function stop(): BelongsTo
    {
        return $this->belongsTo(Stop::class);
    }

    public function attendant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'attendant_id');
    }

    public function authorizedPickup(): BelongsTo
    {
        return $this->belongsTo(AuthorizedPickup::class);
    }

    public function verifiedGuardian(): BelongsTo
    {
        return $this->belongsTo(Guardian::class, 'verified_guardian_id');
    }

    public function unattendedMarkedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'unattended_marked_by');
    }

    public function handoverRecordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handover_recorded_by');
    }

    public function caseNotes(): HasMany
    {
        return $this->hasMany(HandoverCaseNote::class)->oldest('id');
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class);
    }

    public function scopeForProvider(Builder $query, int $providerId): void
    {
        $query->whereHas('trip', fn (Builder $q) => $q->where('provider_id', $providerId));
    }

    public function isOnVan(): bool
    {
        return $this->boarding_status === self::BOARDING_BOARDED && $this->dropped_off_at === null;
    }

    public function isUnattendedOpen(): bool
    {
        return $this->handover_status === self::HANDOVER_UNATTENDED && $this->dropped_off_at === null;
    }
}
