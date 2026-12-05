<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\MeetingPack;
use App\Models\User;

/**
 * 追加面談パック管理の認可ルール。全操作を管理者に限定する。
 */
class MeetingPackPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === UserRole::Admin;
    }

    public function view(User $user, MeetingPack $plan): bool
    {
        return $user->role === UserRole::Admin;
    }

    public function create(User $user): bool
    {
        return $user->role === UserRole::Admin;
    }

    public function update(User $user, MeetingPack $plan): bool
    {
        return $user->role === UserRole::Admin;
    }

    public function delete(User $user, MeetingPack $plan): bool
    {
        return $user->role === UserRole::Admin;
    }

    public function publish(User $user, MeetingPack $plan): bool
    {
        return $user->role === UserRole::Admin;
    }

    public function archive(User $user, MeetingPack $plan): bool
    {
        return $user->role === UserRole::Admin;
    }

    public function unarchive(User $user, MeetingPack $plan): bool
    {
        return $user->role === UserRole::Admin;
    }
}
