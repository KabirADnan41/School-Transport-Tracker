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
     * phone_digits and name_key are derived, never supplied: together with guardian and child they form the
     * unique identity of a pickup person (the same person, however typed, cannot be listed twice; two different
     * people may share a phone). They are set by the saving hook, so writes that skip model events (raw insert(),
     * query-builder update() of phone/name, saveQuietly) would leave them empty or stale; always write through the model.
     */
    protected static function booted(): void
    {
        static::saving(function (self $pickup) {
            // Only when the person's identity can have changed. An admin's approve/reject must never touch the
            // key columns: a row written by an older normaliser could otherwise collide with another row and turn
            // that decision into an error.
            if (! $pickup->exists || $pickup->isDirty(['name', 'phone'])) {
                $pickup->phone_digits = self::digitsOf((string) $pickup->phone);
                $pickup->name_key = self::nameKey((string) $pickup->name);
            }
        });
    }

    /** The one definition of "same phone number": digits only. */
    public static function digitsOf(string $phone): string
    {
        return (string) preg_replace('/\D+/', '', $phone);
    }

    /**
     * The one definition of "same name": Unicode NFC (so composed and decomposed forms of the same Bengali or
     * accented letters match), lower-cased, every run of whitespace collapsed to one space, trimmed.
     * Punctuation and the zero-width JOINER / NON-JOINER (U+200D / U+200C) are deliberately kept: they change how Bengali
     * is written. Other invisible characters that messaging apps add when text is pasted (zero-width space, word joiner,
     * byte-order mark, soft hyphen, left/right-to-left marks) are dropped, so they cannot make one person look like two.
     * NFC needs PHP's intl extension; without it the rest still applies (duplicates are then only caught less often).
     * If this function ever changes, existing rows keep their old keys: ship a migration that re-backfills them.
     */
    public static function nameKey(string $name): string
    {
        // Strip first: an invisible character between a letter and its combining mark would stop NFC composing them.
        $name = preg_replace('/[\x{200B}\x{2060}\x{FEFF}\x{00AD}\x{200E}\x{200F}]/u', '', $name) ?? $name;

        if (class_exists(\Normalizer::class)) {
            $name = \Normalizer::normalize($name, \Normalizer::FORM_C) ?: $name;
        }

        $name = mb_strtolower($name, 'UTF-8');

        return trim(preg_replace('/[\p{Z}\s]+/u', ' ', $name) ?? $name);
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

    /** F14: an attendant may check the face only while their in-progress trip has this child on the van. */
    public function viewableByAttendant(User $attendant): bool
    {
        return $this->isApproved()
            && $this->guardian->provider_id === $attendant->provider_id
            && BoardingEvent::query()
                ->where('student_id', $this->student_id)
                ->where('boarding_status', BoardingEvent::BOARDING_BOARDED)
                ->whereNull('dropped_off_at')
                ->whereHas('trip', fn (Builder $q) => $q
                    ->where('attendant_id', $attendant->id)
                    ->where('provider_id', $attendant->provider_id)
                    ->where('status', Trip::STATUS_IN_PROGRESS))
                ->exists();
    }

    /** An admin may approve or reject; the target must differ from the current status. */
    public function canTransitionTo(string $status): bool
    {
        return in_array($status, [self::STATUS_APPROVED, self::STATUS_REJECTED], true)
            && $this->approval_status !== $status;
    }
}
