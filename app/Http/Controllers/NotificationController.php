<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Notification\IndexRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\View\View;

final class NotificationController extends Controller
{
    public function index(IndexRequest $request): View
    {
        $user = $request->user();
        $tab = $request->validated('tab', 'all');
        // notifications() の作成日時降順に ID 降順を加え、同時刻でも順序を確定する。
        $query = $user->notifications()->orderByDesc('id');

        if ($tab === 'unread') {
            $query->whereNull('read_at');
        }

        return view('notifications.index', [
            'notifications' => $query->paginate(20)->withQueryString(),
            'unreadCount' => $user->unreadNotifications()->count(),
            'tab' => $tab,
        ]);
    }

    public function show(Request $request, string $notification): View
    {
        /** @var DatabaseNotification $ownedNotification */
        $ownedNotification = $request->user()
            ->notifications()
            ->whereKey($notification)
            ->firstOrFail();

        $request->user()
            ->unreadNotifications()
            ->whereKey($ownedNotification->id)
            ->update(['read_at' => now(), 'updated_at' => now()]);

        return view('notifications.show', [
            'notification' => $ownedNotification,
        ]);
    }

    public function markAsRead(Request $request, string $notification): RedirectResponse
    {
        /** @var DatabaseNotification $ownedNotification */
        $ownedNotification = $request->user()
            ->notifications()
            ->whereKey($notification)
            ->firstOrFail();

        // 未読の場合だけ更新し、並行した既読化で既読日時を上書きしない。
        $request->user()
            ->unreadNotifications()
            ->whereKey($ownedNotification->id)
            ->update(['read_at' => now(), 'updated_at' => now()]);

        $targetUrl = ($ownedNotification->data['notification_type'] ?? null) === 'admin_announcement'
            ? route('notifications.show', $ownedNotification)
            : ($ownedNotification->data['url'] ?? route('notifications.index'));

        return redirect()->to($targetUrl);
    }

    public function markAllAsRead(Request $request): RedirectResponse
    {
        $now = now();
        $request->user()
            ->unreadNotifications()
            ->update(['read_at' => $now, 'updated_at' => $now]);

        return redirect()->route('notifications.index');
    }
}
