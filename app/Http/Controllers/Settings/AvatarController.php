<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\AvatarUploadRequest;
use App\Models\User;
use App\UseCases\Settings\DestroyAvatarAction;
use App\UseCases\Settings\StoreAvatarAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AvatarController extends Controller
{
    public function store(AvatarUploadRequest $request, StoreAvatarAction $action): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $action($user, $request->file('avatar'));

        return redirect()
            ->route('settings.profile.edit', ['tab' => 'profile'])
            ->with('success', 'アイコン画像を更新しました。');
    }

    public function destroy(Request $request, DestroyAvatarAction $action): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $action($user);

        return redirect()
            ->route('settings.profile.edit', ['tab' => 'profile'])
            ->with('success', 'アイコン画像を削除しました。');
    }
}
