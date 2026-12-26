<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;

class EnrollmentNotePolicy
{
    public function viewAny(User $user, Enrollment $enrollment): bool
    {
        return $this->canAccessEnrollment($user, $enrollment);
    }

    public function create(User $user, Enrollment $enrollment): bool
    {
        return $this->canAccessEnrollment($user, $enrollment);
    }

    public function update(User $user, EnrollmentNote $note): bool
    {
        $enrollment = $this->activeEnrollment($note);
        if ($enrollment === null) {
            return false;
        }

        if ($user->role === UserRole::Admin) {
            return true;
        }

        return $user->role === UserRole::Coach
            && $note->author_id === $user->id
            && $this->isAssignedCoach($enrollment, $user);
    }

    public function delete(User $user, EnrollmentNote $note): bool
    {
        $enrollment = $this->activeEnrollment($note);
        if ($enrollment === null) {
            return false;
        }

        if ($user->role === UserRole::Admin) {
            return true;
        }

        return $user->role === UserRole::Coach
            && $note->author_id === $user->id
            && $this->isAssignedCoach($enrollment, $user);
    }

    private function canAccessEnrollment(User $user, Enrollment $enrollment): bool
    {
        if ($enrollment->trashed()) {
            return false;
        }

        return match ($user->role) {
            UserRole::Admin => true,
            UserRole::Coach => $this->isAssignedCoach($enrollment, $user),
            UserRole::Student => false,
        };
    }

    private function activeEnrollment(EnrollmentNote $note): ?Enrollment
    {
        $note->loadMissing('enrollment');
        $enrollment = $note->enrollment;

        return $enrollment !== null && ! $enrollment->trashed() ? $enrollment : null;
    }

    private function isAssignedCoach(Enrollment $enrollment, User $coach): bool
    {
        $enrollment->loadMissing('certification.coaches');

        return $enrollment->certification?->coaches->contains('id', $coach->id) ?? false;
    }
}
