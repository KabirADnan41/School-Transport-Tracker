<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Student extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_INACTIVE = 'inactive';

    protected $guarded = [];

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class);
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(Route::class);
    }

    public function stop(): BelongsTo
    {
        return $this->belongsTo(Stop::class);
    }

    public function guardians(): BelongsToMany
    {
        return $this->belongsToMany(Guardian::class)->withTimestamps();
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function isSuspended(): bool
    {
        return $this->status === self::STATUS_SUSPENDED;
    }

    /** Appended to the "boarded" message for a rostered child who was suspended or made inactive since. */
    public function notRidingWarning(): string
    {
        return $this->status === self::STATUS_ACTIVE ? '' : " Warning: {$this->name} is {$this->status}. Check with the dispatcher.";
    }

    public const SUSPENDED_FOR_DUES = 'dues';
    public const SUSPENDED_BY_HAND = 'manual';

    /** Suspended by someone, not by the unpaid-fees rule: payments and the nightly check leave it alone. */
    public function isSuspendedByHand(): bool
    {
        return $this->isSuspended() && $this->suspension_source === self::SUSPENDED_BY_HAND;
    }

    public function suspendService(): void
    {
        $this->update(['status' => self::STATUS_SUSPENDED, 'suspension_source' => self::SUSPENDED_FOR_DUES]);
    }

    public function liftSuspension(): void
    {
        if ($this->isSuspended()) {
            $this->update(['status' => self::STATUS_ACTIVE, 'suspension_source' => null]);
        }
    }
}
