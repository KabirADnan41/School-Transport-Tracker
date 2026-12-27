<?php

namespace App\Services;

use App\Models\AuthorizedPickup;
use App\Models\Guardian;
use App\Models\Student;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * SRS F5: link guardians to students, and manage the pickup persons a guardian
 * nominates (name, relation, phone, photo) for admin approval.
 *
 * Photos live on the private "local" disk and are only served through an
 * authorised controller route, never through a public URL.
 */
class GuardianPickupService
{
    public const PHOTO_DISK = 'local';

    private const DUPLICATE_PERSON = 'A person with that name and phone number is already listed for this child.';

    /**
     * Make the guardian's linked students exactly $studentIds. Students from another
     * provider are refused. Unlinking a child withdraws that guardian's pickup
     * nominations for the child (the guardian can no longer vouch for them).
     *
     * @param  list<int|string>  $studentIds
     * @return array{linked: int, unlinked: int, pickups_removed: int}
     *
     * @throws DomainException when a student does not belong to the guardian's provider, or a
     *                         child would be removed from a guardian whose handover PIN is locked
     */
    public function syncStudents(Guardian $guardian, array $studentIds): array
    {
        $studentIds = array_values(array_unique(array_map('intval', $studentIds)));

        $valid = Student::query()
            ->where('provider_id', $guardian->provider_id)
            ->whereIn('id', $studentIds)
            ->count();

        if ($valid !== count($studentIds)) {
            throw new DomainException('One or more students do not belong to this provider.');
        }

        $photoPaths = [];

        $result = DB::transaction(function () use ($guardian, $studentIds, &$photoPaths) {
            // Locked first, so a wrong PIN cannot set the lock between this check and the unlink.
            $pinLocked = Guardian::query()->lockForUpdate()->findOrFail($guardian->id)->pin_locked;
            $current = $guardian->students()->pluck('students.id')->map(fn ($id) => (int) $id)->all();
            $removed = array_values(array_diff($current, $studentIds));
            $added = array_values(array_diff($studentIds, $current));

            // Unlinking would take the child out from under the lock.
            if ($pinLocked && $removed !== []) {
                throw new DomainException('This guardian\'s handover PIN is locked. A dispatcher must clear the lock before a child is removed.');
            }

            $pickups = $removed === []
                ? collect()
                : $guardian->authorizedPickups()->whereIn('student_id', $removed)->get();

            foreach ($pickups as $pickup) {
                if ($pickup->photo_path) {
                    $photoPaths[] = $pickup->photo_path;
                }
                $pickup->delete();
            }

            $guardian->students()->sync($studentIds);

            return [
                'linked' => count($added),
                'unlinked' => count($removed),
                'pickups_removed' => $pickups->count(),
            ];
        });

        $this->deletePhotos($photoPaths);

        return $result;
    }

    /**
     * Record a new pickup nomination, pending admin approval.
     *
     * @param  array{name: string, relation: string, phone: string}  $data
     *
     * @throws ValidationException when the child is not linked to the guardian, the person is already listed, or the photo cannot be saved
     */
    public function addPickup(Guardian $guardian, Student $student, array $data, UploadedFile $photo): AuthorizedPickup
    {
        if (! $guardian->students()->whereKey($student->id)->exists()) {
            throw ValidationException::withMessages(['student_id' => 'Choose one of your own children.']);
        }

        // A person is identified by normalised name AND phone, so formatting or case differences ("017-1111-1111"
        // vs "01711111111", "Rahim  Uddin" vs "rahim uddin") do not defeat the check, while two different people
        // who share a phone are both allowed. This is only the friendly fast path; the unique key below is what
        // actually guarantees it when two submissions race.
        $alreadyListed = $guardian->authorizedPickups()
            ->where('student_id', $student->id)
            ->where('phone_digits', AuthorizedPickup::digitsOf($data['phone']))
            ->where('name_key', AuthorizedPickup::nameKey($data['name']))
            ->exists();

        if ($alreadyListed) {
            throw ValidationException::withMessages(['phone' => self::DUPLICATE_PERSON]);
        }

        $path = $photo->store("pickups/{$guardian->provider_id}", self::PHOTO_DISK);

        if ($path === false) {
            throw ValidationException::withMessages(['photo' => 'The photo could not be saved. Please try again.']);
        }

        try {
            return AuthorizedPickup::create([
                'guardian_id' => $guardian->id,
                'student_id' => $student->id,
                'name' => $data['name'],
                'relation' => $data['relation'],
                'phone' => $data['phone'],
                'photo_path' => $path,
                'approval_status' => AuthorizedPickup::STATUS_PENDING,
            ]);
        } catch (UniqueConstraintViolationException) {
            // A simultaneous submission of the same person won the race the check above cannot close.
            $this->deletePhotos([$path]);

            throw ValidationException::withMessages(['phone' => self::DUPLICATE_PERSON]);
        } catch (\Throwable $e) {
            $this->deletePhotos([$path]);

            throw $e;
        }
    }

    /** Remove a nomination together with its stored photo. */
    public function removePickup(AuthorizedPickup $pickup): void
    {
        $path = $pickup->photo_path;
        $pickup->delete();

        $this->deletePhotos($path ? [$path] : []);
    }

    /**
     * Admin decision on a nomination. The row is re-read under a lock so two admins
     * acting at once cannot both apply a transition.
     *
     * @throws DomainException when the status would not change or is not a valid decision
     */
    public function review(AuthorizedPickup $pickup, string $status): AuthorizedPickup
    {
        return DB::transaction(function () use ($pickup, $status) {
            $locked = AuthorizedPickup::query()->lockForUpdate()->findOrFail($pickup->id);

            if (! $locked->canTransitionTo($status)) {
                throw new DomainException("{$locked->name} is already {$locked->approval_status}.");
            }

            $locked->update(['approval_status' => $status]);

            return $locked;
        });
    }

    /** @param  list<string>  $paths */
    private function deletePhotos(array $paths): void
    {
        foreach ($paths as $path) {
            Storage::disk(self::PHOTO_DISK)->delete($path);
        }
    }
}
