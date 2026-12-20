<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class ProfileAvatarStorage
{
    /** @return array{path: string, url: string} */
    public function store(UploadedFile $file): array
    {
        $disk = Storage::disk('public');
        $path = $file->store('avatars', 'public');

        if ($path === false) {
            throw new RuntimeException('アイコン画像を保存できませんでした。');
        }

        return ['path' => $path, 'url' => $disk->url($path)];
    }

    public function deleteManagedUrl(?string $url): void
    {
        $path = $this->managedPath($url);

        if ($path !== null && ! Storage::disk('public')->delete($path)) {
            Log::warning('アバター画像の削除に失敗しました。', [
                'path' => $path,
            ]);
        }
    }

    private function managedPath(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        $disk = Storage::disk('public');
        $basePath = parse_url(rtrim($disk->url(''), '/'), PHP_URL_PATH);
        $urlPath = parse_url($url, PHP_URL_PATH);
        $prefix = rtrim(is_string($basePath) ? $basePath : '', '/').'/avatars/';

        if (! is_string($urlPath) || ! str_starts_with($urlPath, $prefix)) {
            return null;
        }

        return 'avatars/'.substr($urlPath, strlen($prefix));
    }
}
