<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\CertificationStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;

class QaReplyPolicy
{
    public function create(User $user, QaThread $thread): bool
    {
        if ($user->status !== UserStatus::InProgress
            || ! in_array($user->role, [UserRole::Student, UserRole::Coach], true)) {
            return false;
        }

        return $this->canAccessThread($user, $thread);
    }

    public function update(User $user, QaReply $reply): bool
    {
        return $user->status === UserStatus::InProgress
            && in_array($user->role, [UserRole::Student, UserRole::Coach], true)
            && $reply->user_id === $user->id
            && $this->canAccessThread($user, $reply->qaThread);
    }

    public function delete(User $user, QaReply $reply): bool
    {
        if ($user->role === UserRole::Admin) {
            return true;
        }

        return $user->status === UserStatus::InProgress
            && in_array($user->role, [UserRole::Student, UserRole::Coach], true)
            && $reply->user_id === $user->id
            && $this->canAccessThread($user, $reply->qaThread);
    }

    private function canAccessThread(User $user, QaThread $thread): bool
    {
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
}
