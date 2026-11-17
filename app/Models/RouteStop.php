<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RouteStop extends Model
{
    use HasFactory;

    protected $guarded = [];

    public function route(): BelongsTo
    {
        return $this->belongsTo(Route::class);
    }

    public function stop(): BelongsTo
    {
        return $this->belongsTo(Stop::class);
    }

    /** Scheduled time at this stop for the given shift ("morning" or "afternoon"). */
    public function scheduledTimeFor(string $shift): ?string
    {
        return $shift === Trip::SHIFT_AFTERNOON
            ? $this->afternoon_scheduled_time
            : $this->morning_scheduled_time;
    }
}
