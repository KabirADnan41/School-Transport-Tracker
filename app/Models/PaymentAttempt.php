<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class PaymentAttempt extends Model
{
    public const PENDING = 'pending';
    public const SUCCEEDED = 'succeeded';
    public const FAILED = 'failed';
    /** The gateway took the money but the invoice could not take it and the refund did not go through: the office must refund it. */
    public const REFUND_DUE = 'refund_due';
    /** A refund_due payment the office has since returned (through the gateway or by hand). */
    public const REFUNDED = 'refunded';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
            'refunded_at' => 'datetime',
            'wallet_number' => 'encrypted',
        ];
    }

    /** Gateway and validation messages can be longer than the VARCHAR(255) column. */
    protected function failureReason(): Attribute
    {
        return Attribute::set(fn (?string $value) => $value === null ? null : Str::limit($value, 252));
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function refunder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refunded_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING && $this->expires_at->isFuture();
    }
}
