<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Incident extends Model
{
    use HasFactory;

    public const STATUS_OPEN = 'open';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_RESOLVED = 'resolved';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_IN_PROGRESS,
        self::STATUS_RESOLVED,
    ];

    public const CATEGORY_BREAKDOWN = 'breakdown';
    public const CATEGORY_ACCIDENT = 'accident';
    public const CATEGORY_BEHAVIOR = 'behavior';

    public const CATEGORIES = [
        self::CATEGORY_BREAKDOWN => 'Breakdown',
        self::CATEGORY_ACCIDENT => 'Accident',
        self::CATEGORY_BEHAVIOR => 'Behavior',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'in_progress_at' => 'datetime',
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

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function scopeForProvider(Builder $query, int $providerId): void
    {
        $query->where('provider_id', $providerId);
    }

    /**
     * Dispatchers see every incident for their provider.
     * Drivers and attendants see incidents they reported or on trips assigned to them.
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where('provider_id', $user->provider_id);

        if ($user->hasRole(User::ROLE_DISPATCHER)) {
            return;
        }

        if ($user->hasRole(User::ROLE_DRIVER, User::ROLE_ATTENDANT)) {
            $query->where(function (Builder $q) use ($user) {
                $q->where('reported_by', $user->id)
                    ->orWhereHas('trip', function (Builder $tripQuery) use ($user) {
                        if ($user->role === User::ROLE_DRIVER) {
                            $tripQuery->where('driver_id', $user->id);
                        } else {
                            $tripQuery->where('attendant_id', $user->id);
                        }
                    });
            });

            return;
        }

        $query->whereRaw('1 = 0');
    }

    public function isVisibleTo(User $user): bool
    {
        return static::query()->visibleTo($user)->whereKey($this->getKey())->exists();
    }

    public function canMoveToInProgress(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    public function canResolve(): bool
    {
        return $this->status === self::STATUS_IN_PROGRESS;
    }

    public function markInProgress(): void
    {
        if (! $this->canMoveToInProgress()) {
            throw new DomainException('Only an open incident can be moved to in progress.');
        }

        $this->update([
            'status' => self::STATUS_IN_PROGRESS,
            'in_progress_at' => now(),
        ]);
    }

    public function resolve(string $note, ?User $resolver = null): void
    {
        $note = trim($note);

        if ($note === '') {
            throw new DomainException('A resolution note is required to resolve an incident.');
        }

        if (! $this->canResolve()) {
            throw new DomainException($this->status === self::STATUS_OPEN
                ? 'Move the incident to in progress before resolving it.'
                : 'This incident is already resolved.');
        }

        $this->update([
            'status' => self::STATUS_RESOLVED,
            'resolution_note' => $note,
            'resolved_at' => now(),
            'resolved_by' => $resolver?->id,
        ]);
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? ucfirst((string) $this->category);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_IN_PROGRESS => 'In progress',
            default => ucfirst((string) $this->status),
        };
    }
}
