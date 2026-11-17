<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Vehicle extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_MAINTENANCE = 'maintenance';
    public const STATUS_RETIRED = 'retired';

    public const STATUSES = [
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_MAINTENANCE => 'Under Maintenance',
        self::STATUS_RETIRED => 'Retired',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'fitness_expiry_date' => 'date',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class);
    }

    public function trips(): HasMany
    {
        return $this->hasMany(Trip::class);
    }

    public function staffAssignments(): HasMany
    {
        return $this->hasMany(StaffAssignment::class);
    }

    /**
     * Check whether the vehicle can be assigned to a route or run a trip.
     * Rule: A vehicle with an expired fitness certificate cannot be assigned.
     */
    public function canBeAssigned(?CarbonInterface $date = null): bool
    {
        return $this->isFitnessValid($date);
    }

    /**
     * The vehicle may run on $date: it is active and its fitness certificate has not expired.
     */
    public function isFitnessValid(?CarbonInterface $date = null): bool
    {
        $date ??= now();

        return $this->status === self::STATUS_ACTIVE
            && $this->fitness_expiry_date !== null
            && $this->fitness_expiry_date->greaterThanOrEqualTo($date->copy()->startOfDay());
    }

    /**
     * Check if the fitness certificate is already expired.
     */
    public function isExpired(?CarbonInterface $date = null): bool
    {
        $date ??= now();

        return $this->fitness_expiry_date !== null
            && $this->fitness_expiry_date->lessThan($date->copy()->startOfDay());
    }

    /**
     * Check if the fitness certificate is expiring within the given threshold (default 30 days).
     */
    public function isExpiringSoon(int $days = 30, ?CarbonInterface $date = null): bool
    {
        $date ??= now();

        if (! $this->fitness_expiry_date || $this->isExpired($date)) {
            return false;
        }

        return $this->fitness_expiry_date->diffInDays($date->copy()->startOfDay()) <= $days;
    }
}
