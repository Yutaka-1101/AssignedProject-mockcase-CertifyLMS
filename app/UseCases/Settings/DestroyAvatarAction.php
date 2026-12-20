<?php

declare(strict_types=1);

namespace App\UseCases\Settings;

use App\Models\User;
use App\Services\ProfileAvatarStorage;
use Illuminate\Support\Facades\DB;

final class DestroyAvatarAction
{
    public function __construct(private readonly ProfileAvatarStorage $storage) {}

    public function __invoke(User $user): User
    {
        $oldUrl = DB::transaction(function () use ($user): ?string {
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $oldUrl = $lockedUser->avatar_url;
            $lockedUser->avatar_url = null;
            $lockedUser->save();

            return $oldUrl;
        });

        $this->storage->deleteManagedUrl($oldUrl);

        return $user->refresh();
    }
}
