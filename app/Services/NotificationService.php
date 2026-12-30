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
    public function __construct(private readonly SmsService $sms) {}

    /**
     * @param  iterable<User|null>  $users
     * @param  int|null  $studentId  the child it is about, so billing notices can be removed once it is paid
     * @return int number of users notified
     */
    public function send(iterable $users, string $type, string $title, string $body, ?int $studentId = null): int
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
                'student_id' => $studentId,
            ]);
        }

        $this->text($recipients, $type, $title, $body);

        return $recipients->count();
    }

    /** Also text the message to guardians' phones, for the types that matter enough to interrupt. */
    private function text(Collection $recipients, string $type, string $title, string $body): void
    {
        if (! $this->sms->sendsType($type)) {
            return;
        }

        $sent = [];

        foreach ($recipients as $user) {
            $number = $this->sms->normalize($user->phone);

            if ($user->role !== User::ROLE_GUARDIAN || $number === null || isset($sent[$number])) {
                continue;
            }

            $sent[$number] = true;
            $this->sms->send($number, "{$title}. {$body}");
        }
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
