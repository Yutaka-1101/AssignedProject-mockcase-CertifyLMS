<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\User;

class EnrollmentGoalPolicy
{
    public function view(User $user, EnrollmentGoal $goal): bool
    {
        if ($user->role === UserRole::Admin) {
            return true;
        }

        $goal->loadMissing('enrollment');
        $enrollment = $goal->enrollment;

        if ($enrollment === null) {
            return false;
        }

        return match ($user->role) {
            UserRole::Student => $enrollment->user_id === $user->id
                && in_array($user->status, [UserStatus::InProgress, UserStatus::Graduated], true),
            UserRole::Coach => $this->isAssignedCoach($enrollment, $user),
        };
    }

    public function create(User $user, Enrollment $enrollment): bool
    {
        return $this->isOwnerInProgressStudent($user, $enrollment);
    }

    public function update(User $user, EnrollmentGoal $goal): bool
    {
        return $this->isOwnerInProgressStudent($user, $goal->enrollment);
    }

    public function delete(User $user, EnrollmentGoal $goal): bool
    {
        return $this->isOwnerInProgressStudent($user, $goal->enrollment);
    }

    public function markAchieved(User $user, EnrollmentGoal $goal): bool
    {
        return $this->isOwnerInProgressStudent($user, $goal->enrollment);
    }

    public function unmarkAchieved(User $user, EnrollmentGoal $goal): bool
    {
        return $this->isOwnerInProgressStudent($user, $goal->enrollment);
    }

    private function isOwnerInProgressStudent(User $user, ?Enrollment $enrollment): bool
    {
        return $enrollment !== null
            && ! $enrollment->trashed()
            && $user->role === UserRole::Student
            && $user->status === UserStatus::InProgress
            && $enrollment->user_id === $user->id;
    }

    private function isAssignedCoach(Enrollment $enrollment, User $coach): bool
    {
        $enrollment->loadMissing('certification.coaches');

        return $enrollment->certification?->coaches->contains('id', $coach->id) ?? false;
    }
}
