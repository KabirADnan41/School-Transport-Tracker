<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Writes in-app notifications (the "notifications" table) for users.
 */
class NotificationService
{
    /**
     * @param  iterable<User|null>  $users
     * @return int number of users notified
     */
    public function send(iterable $users, string $type, string $title, string $body): int
    {
        $recipients = collect($users)->filter()->unique('id');
        // Titles carry student and route names; MySQL rejects more than 255 characters (252 + "...").
        $title = Str::limit($title, 252);

        foreach ($recipients as $user) {
            Notification::create([
                'user_id' => $user->id,
                'type' => $type,
                'title' => $title,
                'body' => $body,
            ]);
        }

        return $recipients->count();
    }

    /** @return Collection<int, User> */
    public function dispatchersOf(int $providerId): Collection
    {
        return User::query()
            ->where('provider_id', $providerId)
            ->where('role', User::ROLE_DISPATCHER)
            ->where('is_active', true)
            ->get();
    }

    /** @return Collection<int, User> */
    public function adminsOf(int $providerId): Collection
    {
        return User::query()
            ->where('provider_id', $providerId)
            ->where('role', User::ROLE_ADMIN)
            ->where('is_active', true)
            ->get();
    }

    /**
     * Guardian user accounts linked to the given students.
     *
     * @param  iterable<Student>  $students
     * @return Collection<int, User>
     */
    public function guardianUsersOf(iterable $students): Collection
    {
        $students = $students instanceof EloquentCollection
            ? $students
            : new EloquentCollection(collect($students)->all());

        return $students
            ->loadMissing('guardians.user')
            ->toBase()
            ->flatMap(fn (Student $student) => $student->guardians->pluck('user'))
            ->filter(fn (?User $user) => $user?->is_active)
            ->unique('id')
            ->values();
    }
}
