<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A day a provider does not run trips. Scoped to one provider (tenant). */
class Holiday extends Model
{
    protected $fillable = ['provider_id', 'date', 'name'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
        ];
    }

    public function scopeForProvider(Builder $query, int $providerId): void
    {
        $query->where('provider_id', $providerId);
    }

    /** The provider's holiday on $date, if it has one. */
    public static function forProviderOn(int $providerId, CarbonInterface $date): ?self
    {
        return static::query()
            ->forProvider($providerId)
            ->whereDate('date', $date->toDateString())
            ->first();
    }
}
