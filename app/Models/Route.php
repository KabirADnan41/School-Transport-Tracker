<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Route extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'monthly_fee' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class);
    }

    /** Stops on this route in pickup order. */
    public function routeStops(): HasMany
    {
        return $this->hasMany(RouteStop::class)->orderBy('stop_order');
    }

    public function staffAssignments(): HasMany
    {
        return $this->hasMany(StaffAssignment::class);
    }

    public function students(): HasMany
    {
        return $this->hasMany(Student::class);
    }

    public function trips(): HasMany
    {
        return $this->hasMany(Trip::class);
    }

    public function stops(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Stop::class, 'route_stops')
            ->withPivot(['id', 'stop_order', 'morning_scheduled_time', 'afternoon_scheduled_time'])
            ->orderByPivot('stop_order');
    }

    /** Seats on the smallest bus assigned to this route, or null when no bus is assigned yet. */
    public function seatCapacity(): ?int
    {
        $capacity = $this->staffAssignments()->active()->with('vehicle')->get()->pluck('vehicle.capacity')->filter()->min();

        return $capacity === null ? null : (int) $capacity;
    }

    /** Students who occupy a seat: everyone not marked inactive. */
    public function seatsTaken(): int
    {
        return $this->students()->where('status', '!=', Student::STATUS_INACTIVE)->count();
    }

    /** Room for another student. A route with no bus assigned yet has no known limit. */
    public function hasAvailableSeats(): bool
    {
        $capacity = $this->seatCapacity();

        return $capacity === null || $this->seatsTaken() < $capacity;
    }

    /**
     * The one seat check: riders plus approved, unapplied route changes must fit the bus.
     * Call inside a transaction: it locks the route row first, so seat takers queue.
     *
     * @param  int  $joining  riders about to be added
     * @param  int|null  $capacity  bus about to serve the route; null = the buses already on it
     * @param  int|null  $studentId  the rider being added, so their own reservation is not counted twice
     * @return string|null why the seats do not fit
     */
    public static function seatError(int $routeId, int $joining = 0, ?int $capacity = null, ?int $studentId = null): ?string
    {
        $route = static::query()->lockForUpdate()->findOrFail($routeId);
        $capacity ??= $route->seatCapacity();

        if ($capacity === null) {
            return null;
        }

        $needed = $route->seatsTaken() + $route->seatsReserved($studentId) + $joining;

        return $needed <= $capacity ? null
            : "{$route->name} is full: {$needed} seats needed, {$capacity} on the bus (approved route changes count).";
    }

    /** Seats promised to approved route changes that have not moved their student here yet. */
    public function seatsReserved(?int $exceptStudentId = null): int
    {
        return RouteChangeRequest::query()
            ->when($exceptStudentId, fn ($q) => $q->where('student_id', '!=', $exceptStudentId))
            ->where('requested_route_id', $this->id)
            ->where('status', RouteChangeRequest::STATUS_APPROVED)
            ->whereNull('applied_at')
            // A stop change within this route, or an inactive student, adds no rider.
            ->whereHas('student', fn ($q) => $q->where('status', '!=', Student::STATUS_INACTIVE)
                ->where(fn ($q) => $q->whereNull('route_id')->orWhere('route_id', '!=', $this->id)))
            ->count();
    }

    public function nextStopOrder(): int
    {
        return ((int) $this->routeStops()->max('stop_order')) + 1;
    }
}
