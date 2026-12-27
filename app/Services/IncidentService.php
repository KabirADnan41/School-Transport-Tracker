<?php

namespace App\Services;

use App\Models\Incident;
use App\Models\Trip;
use App\Models\User;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * SRS F16: Incident reporting & resolution.
 *
 * Drivers, attendants and dispatchers report incidents (breakdown, accident, behavior)
 * with description and optional photo. Status moves open -> in_progress -> resolved,
 * and a resolution note is required to resolve an incident.
 */
class IncidentService
{
    public const PHOTO_DISK = 'local';

    public function __construct(private NotificationService $notifier) {}

    /**
     * @param  array{category: string, description: string, trip_id?: int|null}  $data
     */
    public function report(User $reporter, array $data, ?UploadedFile $photo = null): Incident
    {
        $providerId = $reporter->provider_id;

        if ($providerId === null) {
            throw new DomainException('A provider account is required to report an incident.');
        }

        $trip = null;
        if (! empty($data['trip_id'])) {
            $trip = Trip::query()->find($data['trip_id']);

            if (! $trip || ! $trip->isVisibleTo($reporter)) {
                throw ValidationException::withMessages([
                    'trip_id' => 'Choose a valid trip assigned to you.',
                ]);
            }
        }

        $path = null;
        if ($photo !== null) {
            $path = $photo->store("incidents/{$providerId}", self::PHOTO_DISK);

            if ($path === false) {
                throw ValidationException::withMessages([
                    'photo' => 'The photo could not be saved. Please try again.',
                ]);
            }
        }

        try {
            $incident = DB::transaction(function () use ($providerId, $reporter, $trip, $data, $path) {
                $incident = Incident::create([
                    'provider_id' => $providerId,
                    'trip_id' => $trip?->id,
                    'reported_by' => $reporter->id,
                    'category' => $data['category'],
                    'description' => trim($data['description']),
                    'photo_path' => $path,
                    'status' => Incident::STATUS_OPEN,
                ]);

                $dispatchers = $this->notifier
                    ->dispatchersOf($providerId)
                    ->reject(fn (User $dispatcher) => $dispatcher->id === $reporter->id);

                $routePart = $trip ? " on {$trip->route->name} ({$trip->shift})" : '';
                $this->notifier->send(
                    $dispatchers,
                    'incident_reported',
                    "{$incident->categoryLabel()} incident reported",
                    "{$reporter->name} reported a {$incident->category} incident{$routePart}: {$incident->description}",
                );

                return $incident;
            });
        } catch (\Throwable $e) {
            if ($path !== null) {
                Storage::disk(self::PHOTO_DISK)->delete($path);
            }

            throw $e;
        }

        return $incident;
    }

    public function markInProgress(Incident $incident): Incident
    {
        return DB::transaction(function () use ($incident) {
            $locked = Incident::query()->lockForUpdate()->findOrFail($incident->id);
            $locked->markInProgress();

            return $locked;
        });
    }

    public function resolve(Incident $incident, User $resolver, string $note): Incident
    {
        $cleanNote = trim($note);

        if ($cleanNote === '') {
            throw ValidationException::withMessages([
                'resolution_note' => 'A resolution note is required to resolve an incident.',
            ]);
        }

        return DB::transaction(function () use ($incident, $resolver, $cleanNote) {
            $locked = Incident::query()->lockForUpdate()->findOrFail($incident->id);
            $locked->resolve($cleanNote, $resolver);

            if ($locked->reported_by !== $resolver->id) {
                $locked->loadMissing('reporter');
                $this->notifier->send(
                    [$locked->reporter],
                    'incident_resolved',
                    "{$locked->categoryLabel()} incident resolved",
                    "Your {$locked->category} incident was resolved by {$resolver->name}. Note: {$cleanNote}",
                );
            }

            return $locked;
        });
    }
}
