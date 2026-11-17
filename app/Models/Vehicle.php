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

    protected $guarded = [];

    protected function casts(): array
    {
        return [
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

    /** The vehicle may run on $date: it is active and its fitness certificate has not expired. */
    public function isFitnessValid(?CarbonInterface $date = null): bool
    {
        $date ??= now();

        return $this->status === self::STATUS_ACTIVE
            && $this->fitness_expiry_date !== null
            && $this->fitness_expiry_date->greaterThanOrEqualTo($date->copy()->startOfDay());
    }
}
