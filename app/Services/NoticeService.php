<?php

namespace App\Services;

use App\Models\Notice;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * SRS F20: publishes a provider notice and copies it into the in-app notification list of the
 * guardians concerned. The caller must already have checked that the route belongs to the author.
 */
class NoticeService
{
    public function __construct(private NotificationService $notifier) {}

    /**
     * Saves the notice and its notifications together, or neither.
     *
     * @param  int|null  $routeId  null = every route of the author's provider
     * @return int number of guardians notified
     */
    public function publish(User $author, ?int $routeId, string $title, string $body): int
    {
        return DB::transaction(function () use ($author, $routeId, $title, $body) {
            Notice::create([
                'provider_id' => $author->provider_id,
                'route_id' => $routeId,
                'posted_by' => $author->id,
                'title' => $title,
                'body' => $body,
                'published_at' => now(),
            ]);

            $students = Student::query()
                ->where('provider_id', $author->provider_id)
                ->whereIn('status', config('transport.notices.student_statuses'))
                ->when($routeId, fn ($q) => $q->where('route_id', $routeId), fn ($q) => $q->whereNotNull('route_id'))
                ->get();

            return $this->notifier->send($this->notifier->guardianUsersOf($students), 'notice', $title, $body);
        });
    }
}
