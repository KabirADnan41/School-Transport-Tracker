<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Notice extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
        ];
    }

    /** The route it was sent to; null = all routes. */
    public function route(): BelongsTo
    {
        return $this->belongsTo(Route::class);
    }

    /**
     * Notices the user may read: their provider's only, and for a guardian only the provider-wide
     * ones and those for a route one of their children currently rides.
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where('provider_id', $user->provider_id);

        if ($user->role !== User::ROLE_GUARDIAN) {
            return;
        }

        $routeIds = $user->guardian?->students()
            ->whereIn('students.status', config('transport.notices.student_statuses'))
            ->pluck('students.route_id')->filter()->all() ?? [];

        // A guardian with no child on a route is nobody's audience: not even all-routes notices reach them.
        if ($routeIds === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(fn (Builder $q) => $q->whereNull('route_id')->orWhereIn('route_id', $routeIds));
    }
}
