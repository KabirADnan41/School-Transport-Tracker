<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Audit record of a cleared handover PIN lock (F14). Never holds a PIN. */
class PinLockClearance extends Model
{
    protected $guarded = [];
}
