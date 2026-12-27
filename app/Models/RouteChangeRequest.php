<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RouteChangeRequest extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'decided_at' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function guardian(): BelongsTo
    {
        return $this->belongsTo(Guardian::class);
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(Route::class, 'requested_route_id');
    }

    public function stop(): BelongsTo
    {
        return $this->belongsTo(Stop::class, 'requested_stop_id');
    }

    /** Still in play: waiting for a decision, or approved and waiting to be applied. */
    public function scopeOpen(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->where('status', self::STATUS_PENDING)
            ->orWhere(fn (Builder $q) => $q->where('status', self::STATUS_APPROVED)->whereNull('applied_at')));
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_PENDING
            || ($this->status === self::STATUS_APPROVED && $this->applied_at === null);
    }
}
