<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TripChecklist extends Model
{
    use HasFactory;

    public const ITEMS = [
        'tyres_ok' => 'Tyres',
        'brakes_ok' => 'Brakes',
        'lights_ok' => 'Lights',
        'first_aid_ok' => 'First-aid kit',
        'doors_ok' => 'Doors',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return array_fill_keys([...array_keys(self::ITEMS), 'passed'], 'boolean');
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    /** @return list<string> labels of the items that failed */
    public function failedItems(): array
    {
        return array_values(array_filter(
            self::ITEMS,
            fn (string $label, string $field) => ! $this->{$field},
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    public function evaluatePass(): bool
    {
        return $this->failedItems() === [];
    }
}
