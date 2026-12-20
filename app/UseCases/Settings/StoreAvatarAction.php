<?php

declare(strict_types=1);

namespace App\UseCases\Settings;

use App\Models\User;
use App\Services\ProfileAvatarStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class StoreAvatarAction
{
    public function __construct(private readonly ProfileAvatarStorage $storage) {}

    public function __invoke(User $user, UploadedFile $file): void
    {
        $newPath = null;
        $oldUrl = null;

        try {
            DB::transaction(function () use ($user, $file, &$newPath, &$oldUrl): void {
                $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
                $oldUrl = $lockedUser->avatar_url;
                $stored = $this->storage->store($file);
                $newPath = $stored['path'];
                $lockedUser->avatar_url = $stored['url'];
                $lockedUser->save();
            });
        } catch (Throwable $exception) {
            if ($newPath !== null && ! Storage::disk('public')->delete($newPath)) {
                Log::warning('更新失敗後のアバター画像の削除に失敗しました。', [
                    'path' => $newPath,
                    'user_id' => $user->getKey(),
                ]);
            }

            throw $exception;
        }

        if ($oldUrl !== null) {
            $this->storage->deleteManagedUrl($oldUrl);
        }
    }
}
