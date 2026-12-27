<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Who did or noted what, and when: notes on an unattended (F15) case, a dispatcher's correction of a
 * boarded child (F11) and a replacement attendant (F3, trip_id only). Never evidence of a handover.
 */
class HandoverCaseNote extends Model
{
    protected $guarded = [];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
