<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    use HasFactory;

    /** Typed in by the office (cash, or a bKash / bank / card payment someone reported). */
    public const SOURCE_OFFICE = 'office';
    /** Taken by the payment gateway when a guardian paid online. */
    public const SOURCE_ONLINE = 'online';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /** Stored, not guessed from the recorder: a deleted staff account must not turn an office payment into an online one. */
    public function isOnline(): bool
    {
        return $this->source === self::SOURCE_ONLINE;
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
