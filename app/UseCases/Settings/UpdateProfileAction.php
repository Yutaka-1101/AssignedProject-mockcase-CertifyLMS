<?php

declare(strict_types=1);

namespace App\UseCases\Settings;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class UpdateProfileAction
{
    /** @param array{name: string, bio?: ?string, meeting_url?: ?string} $validated */
    public function __invoke(User $user, array $validated): void
    {
        DB::transaction(function () use ($user, $validated): void {
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $lockedUser->name = $validated['name'];
            $lockedUser->bio = $validated['bio'] ?? null;

            if ($lockedUser->role === UserRole::Coach) {
                $lockedUser->meeting_url = $validated['meeting_url'] ?? null;
            }

            $lockedUser->save();
        });
    }
}
