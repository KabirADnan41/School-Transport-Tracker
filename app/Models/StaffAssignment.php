<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffAssignment extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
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

    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** The driver, attendant or vehicle is already booked on another active assignment for this shift. */
    public function hasShiftConflict(): bool
    {
        return static::query()
            ->active()
            ->where('shift', $this->shift)
            ->when($this->exists, fn (Builder $q) => $q->whereKeyNot($this->getKey()))
            ->where(function (Builder $q) {
                $q->where('vehicle_id', $this->vehicle_id)
                    ->orWhere('driver_id', $this->driver_id)
                    ->when($this->attendant_id, fn (Builder $q) => $q->orWhere('attendant_id', $this->attendant_id));
            })
            ->exists();
    }
}
