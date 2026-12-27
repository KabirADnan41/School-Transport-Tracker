<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    public const ROLE_ADMIN = 'admin';
    public const ROLE_DISPATCHER = 'dispatcher';
    public const ROLE_DRIVER = 'driver';
    public const ROLE_ATTENDANT = 'attendant';
    public const ROLE_GUARDIAN = 'guardian';

    public const ROLES = [
        self::ROLE_ADMIN => 'Provider Admin',
        self::ROLE_DISPATCHER => 'Dispatcher',
        self::ROLE_DRIVER => 'Driver',
        self::ROLE_ATTENDANT => 'Attendant',
        self::ROLE_GUARDIAN => 'Guardian',
    ];

    protected $fillable = [
        'provider_id',
        'name',
        'email',
        'phone',
        'password',
        'role',
        'is_active',
    ];

    // Mirrors the column default, so a freshly created user is not read as inactive.
    protected $attributes = ['is_active' => true];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class);
    }

    /** Guardian profile, for users with the guardian role. */
    public function guardian(): HasOne
    {
        return $this->hasOne(Guardian::class);
    }

    public function hasRole(string ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    public function roleLabel(): string
    {
        return self::ROLES[$this->role] ?? ucfirst((string) $this->role);
    }

    /**
     * An account can sign in only if it is active and its provider (if any) is active.
     */
    public function canSignIn(): bool
    {
        return $this->is_active && ($this->provider === null || $this->provider->is_active);
    }
}
