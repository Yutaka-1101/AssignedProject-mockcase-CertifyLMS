<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Models\User;
use App\Notifications\BusinessEventNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NotificationControllerTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function notificationTabs(): array
    {
        return ['all' => ['all'], 'unread' => ['unread']];
    }

    #[DataProvider('notificationTabs')]
    public function test_notifications_with_same_creation_time_have_no_duplicates_or_gaps_across_pages(string $tab): void
    {
        $user = User::factory()->student()->inProgress()->create();
        $createdAt = now()->startOfSecond();
        $expectedIds = [];
        for ($index = 0; $index < 45; $index++) {
            // 挿入順と ID 順を変え、偶然の DB 取得順に依存しないようにする。
            $id = sprintf('%08x-0000-4000-8000-000000000000', ($index * 17) % 45 + 1);
            $expectedIds[] = $id;
            $user->notifications()->create([
                'id' => $id,
                'type' => BusinessEventNotification::class,
                'data' => ['title' => '同時刻の通知', 'notification_type' => 'chat_message_received'],
                'read_at' => null,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }
        rsort($expectedIds, SORT_STRING);

        $this->actingAs($user);
        $actualIds = [];
        foreach ([1 => 20, 2 => 20, 3 => 5] as $page => $expectedCount) {
            $response = $this->get(route('notifications.index', ['tab' => $tab, 'page' => $page]))
                ->assertOk();
            $notifications = $response->viewData('notifications');
            $this->assertSame(45, $notifications->total());
            $this->assertCount($expectedCount, $notifications);
            $this->assertSame(array_slice($expectedIds, ($page - 1) * 20, 20), $notifications->pluck('id')->all());
            $actualIds = array_merge($actualIds, $notifications->pluck('id')->all());
        }

        $this->assertCount(45, array_unique($actualIds));
        $this->assertSame($expectedIds, $actualIds);
    }

    public function test_notifications_are_sorted_by_creation_time_before_id(): void
    {
        $user = User::factory()->student()->inProgress()->create();
        $olderId = 'ffffffff-0000-4000-8000-000000000000';
        $newerId = '00000001-0000-4000-8000-000000000000';
        foreach ([$olderId => now()->subHour(), $newerId => now()] as $id => $createdAt) {
            $user->notifications()->create([
                'id' => $id,
                'type' => BusinessEventNotification::class,
                'data' => ['title' => '通知'],
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }

        $this->actingAs($user)->get(route('notifications.index'))
            ->assertOk()
            ->assertViewHas('notifications', fn ($items) => $items->pluck('id')->all() === [$newerId, $olderId]);
    }

    public function test_user_sees_only_own_notifications_and_can_filter_unread(): void
    {
        Mail::fake();
        $user = User::factory()->student()->inProgress()->create();
        $other = User::factory()->coach()->inProgress()->create();
        $unread = new BusinessEventNotification('chat_message_received', '新着', '本文', '/chat-rooms/room-1');
        $read = new BusinessEventNotification('qa_reply_received', '回答', '本文', '/qa-board/thread-1');
        $user->notify($unread);
        $user->notify($read);
        $readNotification = $user->notifications()
            ->where('data->notification_type', 'qa_reply_received')
            ->firstOrFail();
        $readNotification->markAsRead();
        $other->notify(new BusinessEventNotification('meeting_reserved', '予約', '本文', '/coach/meetings'));

        $this->actingAs($user)->get(route('notifications.index'))
            ->assertOk()
            ->assertViewHas('notifications', fn ($items) => $items->total() === 2)
            ->assertViewHas('unreadCount', 1);

        $this->actingAs($user)->get(route('notifications.index', ['tab' => 'unread']))
            ->assertOk()
            ->assertViewHas('notifications', fn ($items) => $items->total() === 1)
            ->assertViewHas('tab', 'unread');
    }

    public function test_marking_own_notification_read_redirects_to_business_page(): void
    {
        Mail::fake();
        $user = User::factory()->student()->inProgress()->create();
        $user->notify(new BusinessEventNotification('chat_message_received', '新着', '本文', '/chat-rooms/room-1'));
        $notification = $user->notifications()->firstOrFail();

        $this->actingAs($user)
            ->post(route('notifications.markAsRead', $notification->id))
            ->assertRedirect('/chat-rooms/room-1');

        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_admin_announcement_notification_opens_full_detail_and_marks_read(): void
    {
        $user = User::factory()->student()->inProgress()->create();
        $body = str_repeat('お知らせの本文です。', 500);
        $user->notifyNow(new BusinessEventNotification(
            'admin_announcement',
            '運営からのお知らせ',
            $body,
            route('notifications.index', [], false),
        ), ['database']);
        $notification = $user->notifications()->firstOrFail();

        $this->actingAs($user)
            ->post(route('notifications.markAsRead', $notification->id))
            ->assertRedirect(route('notifications.show', $notification));

        $this->get(route('notifications.show', $notification))
            ->assertOk()
            ->assertViewIs('notifications.show')
            ->assertSee('運営からのお知らせ')
            ->assertSee($body);

        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_user_cannot_view_another_users_notification_detail(): void
    {
        $owner = User::factory()->student()->inProgress()->create();
        $other = User::factory()->student()->inProgress()->create();
        $owner->notifyNow(new BusinessEventNotification(
            'admin_announcement',
            '運営からのお知らせ',
            '本文です。',
            route('notifications.index', [], false),
        ), ['database']);
        $notification = $owner->notifications()->firstOrFail();

        $this->actingAs($other)
            ->get(route('notifications.show', $notification))
            ->assertNotFound();

        $this->assertNull($notification->fresh()->read_at);
    }

    public function test_user_cannot_mark_another_users_notification_read(): void
    {
        Mail::fake();
        $owner = User::factory()->student()->inProgress()->create();
        $other = User::factory()->student()->inProgress()->create();
        $owner->notify(new BusinessEventNotification('qa_reply_received', '回答', '本文', '/qa-board/thread-1'));
        $notification = $owner->notifications()->firstOrFail();

        $this->actingAs($other)
            ->post(route('notifications.markAsRead', $notification->id))
            ->assertNotFound();

        $this->assertNull($notification->fresh()->read_at);
    }

    public function test_marking_already_read_notification_does_not_overwrite_read_time(): void
    {
        Mail::fake();
        $user = User::factory()->student()->inProgress()->create();
        $user->notify(new BusinessEventNotification('chat_message_received', '新着', '本文', '/chat-rooms/room-1'));
        $notification = $user->notifications()->firstOrFail();
        $readAt = now()->subDay();
        $notification->forceFill(['read_at' => $readAt])->save();

        Carbon::setTestNow(now()->addHour());
        try {
            $this->actingAs($user)
                ->post(route('notifications.markAsRead', $notification->id))
                ->assertRedirect('/chat-rooms/room-1');
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame($readAt->timestamp, $notification->fresh()->read_at->timestamp);
    }

    public function test_mark_all_as_read_updates_only_current_users_unread_notifications(): void
    {
        Mail::fake();
        $user = User::factory()->student()->inProgress()->create();
        $other = User::factory()->coach()->inProgress()->create();
        $user->notify(new BusinessEventNotification('chat_message_received', '新着', '本文', '/chat-rooms/room-1'));
        $user->notify(new BusinessEventNotification('qa_reply_received', '回答', '本文', '/qa-board/thread-1'));
        $user->notify(new BusinessEventNotification('meeting_canceled', 'キャンセル', '本文', '/meetings'));
        $alreadyRead = $user->notifications()
            ->where('data->notification_type', 'meeting_canceled')
            ->firstOrFail();
        $readAt = now()->subDay();
        $alreadyRead->forceFill(['read_at' => $readAt])->save();

        $other->notify(new BusinessEventNotification('meeting_reserved', '予約', '本文', '/coach/meetings'));
        $otherNotification = $other->notifications()->firstOrFail();

        $this->actingAs($user)
            ->post(route('notifications.markAllAsRead'))
            ->assertRedirect(route('notifications.index'));

        $this->assertSame(0, $user->unreadNotifications()->count());
        $this->assertSame(3, $user->notifications()->whereNotNull('read_at')->count());
        $this->assertSame($readAt->timestamp, $alreadyRead->fresh()->read_at->timestamp);
        $this->assertNull($otherNotification->fresh()->read_at);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('notifications.index'))->assertRedirect(route('login'));
        $this->get(route('notifications.show', 'notification-id'))->assertRedirect(route('login'));
        $this->post(route('notifications.markAsRead', 'notification-id'))
            ->assertRedirect(route('login'));
        $this->post(route('notifications.markAllAsRead'))
            ->assertRedirect(route('login'));
    }
}
