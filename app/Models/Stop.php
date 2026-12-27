<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Stop extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class);
    }

    public function routeStops(): HasMany
    {
        return $this->hasMany(RouteStop::class);
    }

    public function tripStops(): HasMany
    {
        return $this->hasMany(TripStop::class);
    }

    public function students(): HasMany
    {
        return $this->hasMany(Student::class);
    }

    /** A stop with students assigned cannot be deleted. */
    public function hasAssignedStudents(): bool
    {
        return $this->students()->exists();
    }

    /** A stop can only be deleted once no route or past trip uses it and no students are assigned. */
    public function canBeDeleted(): bool
    {
        return ! $this->hasAssignedStudents() && ! $this->routeStops()->exists() && ! $this->tripStops()->exists();
    }
}
