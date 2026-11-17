<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TripStop extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'arrived_at' => 'datetime',
            'delay_minutes' => 'integer',
        ];
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    public function stop(): BelongsTo
    {
        return $this->belongsTo(Stop::class);
    }

    /** The scheduled arrival as a full date-time on the trip's date. */
    public function scheduledAt(): ?CarbonImmutable
    {
        if ($this->scheduled_time === null) {
            return null;
        }

        return CarbonImmutable::parse($this->trip->trip_date->toDateString().' '.$this->scheduled_time);
    }

    public function isDelayed(): bool
    {
        return $this->delay_minutes !== null
            && $this->delay_minutes >= config('transport.delay.alert_minutes');
    }
}
