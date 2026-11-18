<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person a guardian nominates to collect one of their children (SRS F5).
 * Nominations start as pending; a provider admin approves or rejects them.
 */
class AuthorizedPickup extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_APPROVED, self::STATUS_REJECTED];

    protected $fillable = [
        'guardian_id',
        'student_id',
        'name',
        'relation',
        'phone',
        'photo_path',
        'approval_status',
    ];

    /**
     * phone_digits is derived, never supplied: it backs the unique (guardian, child, person) key.
     * It is set by the saving hook, so writes that skip model events (raw insert(), query-builder
     * update() of phone, saveQuietly) would leave it empty or stale; always write through the model.
     */
    protected static function booted(): void
    {
        static::saving(function (self $pickup) {
            $pickup->phone_digits = self::digitsOf((string) $pickup->phone);
        });
    }

    /** The one definition of "same phone number" shared by the duplicate pre-check and the unique key. */
    public static function digitsOf(string $phone): string
    {
        return (string) preg_replace('/\D+/', '', $phone);
    }

    public function guardian(): BelongsTo
    {
        return $this->belongsTo(Guardian::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** Pickups nominated by guardians of the given provider (tenant scope). */
    public function scopeForProvider(Builder $query, int $providerId): void
    {
        $query->whereHas('guardian', fn (Builder $q) => $q->where('provider_id', $providerId));
    }

    public function isApproved(): bool
    {
        return $this->approval_status === self::STATUS_APPROVED;
    }

    /** An admin may approve or reject; the target must differ from the current status. */
    public function canTransitionTo(string $status): bool
    {
        return in_array($status, [self::STATUS_APPROVED, self::STATUS_REJECTED], true)
            && $this->approval_status !== $status;
    }
}
