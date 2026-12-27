<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Trip extends Model
{
    use HasFactory;

    public const SHIFT_MORNING = 'morning';
    public const SHIFT_AFTERNOON = 'afternoon';

    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'trip_date' => 'date',
            'started_at' => 'datetime',
            'roster_taken_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class);
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(Route::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function attendant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'attendant_id');
    }

    public function tripStops(): HasMany
    {
        return $this->hasMany(TripStop::class)->orderBy('stop_order');
    }

    public function checklist(): HasOne
    {
        return $this->hasOne(TripChecklist::class);
    }

    public function locationPings(): HasMany
    {
        return $this->hasMany(LocationPing::class);
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class);
    }

    public function incidents(): HasMany
    {
        return $this->hasMany(Incident::class);
    }

    public function boardingEvents(): HasMany
    {
        return $this->hasMany(BoardingEvent::class);
    }

    /** Trips a user may see: staff see their provider's trips, crew see their own, guardians see their children's routes. */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where('provider_id', $user->provider_id);

        match ($user->role) {
            User::ROLE_DRIVER => $query->where('driver_id', $user->id),
            User::ROLE_ATTENDANT => $query->where('attendant_id', $user->id),
            User::ROLE_GUARDIAN => $query->whereIn('route_id',
                $user->guardian?->students()->whereNotNull('students.route_id')
                    ->where('students.status', '!=', Student::STATUS_INACTIVE)->pluck('students.route_id') ?? []),
            default => null,
        };
    }

    public function isVisibleTo(User $user): bool
    {
        return static::query()->visibleTo($user)->whereKey($this->getKey())->exists();
    }

    /** False when no working attendant is on the trip (none assigned, deactivated or moved to another job): dispatch marks then. */
    public function hasAttendant(): bool
    {
        return $this->attendant_id !== null && User::query()
            ->whereKey($this->attendant_id)
            ->where('provider_id', $this->provider_id)
            ->where('role', User::ROLE_ATTENDANT)
            ->where('is_active', true)
            ->exists();
    }

    /** Admins and dispatchers of the provider, or the trip's own driver or attendant, may run the trip. */
    public function canBeOperatedBy(User $user): bool
    {
        if ($user->provider_id !== $this->provider_id) {
            return false;
        }

        return $user->hasRole(User::ROLE_ADMIN, User::ROLE_DISPATCHER)
            || $user->id === $this->driver_id
            || $user->id === $this->attendant_id;
    }

    /** Scheduled, and (when required) with a checklist that passed on the day of the start. */
    public function canStart(?CarbonInterface $at = null): bool
    {
        if ($this->status !== self::STATUS_SCHEDULED) {
            return false;
        }

        if (config('transport.require_checklist')) {
            return $this->checklist?->passed && $this->checklist->updated_at->isSameDay($at ?? now());
        }

        return true;
    }

    /** A trip can be closed once it is running and every stop has been reached. */
    public function canClose(): bool
    {
        return $this->status === self::STATUS_IN_PROGRESS
            && ! $this->tripStops()->whereNull('arrived_at')->exists();
    }

    /** Largest delay recorded so far on this trip, in minutes. */
    public function maxDelay(): int
    {
        return (int) $this->tripStops->max('delay_minutes');
    }
}
