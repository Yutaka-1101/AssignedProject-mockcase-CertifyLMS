<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\CertificationStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Certification;
use App\Models\QaThread;
use App\Models\User;

class QaThreadPolicy
{
    public function viewAny(User $user): bool
    {
        if ($user->role === UserRole::Admin) {
            return true;
        }

        return $user->status === UserStatus::InProgress
            && in_array($user->role, [UserRole::Student, UserRole::Coach], true);
    }

    public function view(User $user, QaThread $thread): bool
    {
        if ($user->role === UserRole::Admin) {
            return true;
        }

        if ($user->status !== UserStatus::InProgress) {
            return false;
        }

        $thread->loadMissing('certification');

        if ($thread->certification->status !== CertificationStatus::Published) {
            return false;
        }

        if ($user->role === UserRole::Student) {
            return true;
        }

        return $user->role === UserRole::Coach
            && $thread->certification->coaches()->where('users.id', $user->id)->exists();
    }

    public function create(User $user): bool
    {
        return $user->role === UserRole::Student
            && $user->status === UserStatus::InProgress;
    }

    public function createForCertification(User $user, Certification $certification): bool
    {
        return $this->create($user)
            && $certification->status === CertificationStatus::Published;
    }

    public function update(User $user, QaThread $thread): bool
    {
        return $user->role === UserRole::Student
            && $user->status === UserStatus::InProgress
            && $thread->user_id === $user->id
            && $this->view($user, $thread);
    }

    public function delete(User $user, QaThread $thread): bool
    {
        if ($user->role === UserRole::Admin) {
            return true;
        }

        return $user->role === UserRole::Student
            && $user->status === UserStatus::InProgress
            && $thread->user_id === $user->id
            && $this->view($user, $thread)
            && !$thread->replies()->exists();
    }

    public function resolve(User $user, QaThread $thread): bool
    {
        return $user->role === UserRole::Student
            && $user->status === UserStatus::InProgress
            && $thread->user_id === $user->id
            && $this->view($user, $thread);
    }

    public function unresolve(User $user, QaThread $thread): bool
    {
        return $this->resolve($user, $thread);
    }
}
