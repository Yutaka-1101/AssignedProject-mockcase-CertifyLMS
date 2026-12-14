<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\BusinessEventNotification;
use App\Services\BusinessNotificationService;
use Error;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Facades\Notification;
use PDOException;
use Tests\TestCase;

class BusinessNotificationServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_chat_notifies_other_active_student_and_coach_members_but_not_sender_or_admin(): void
    {
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create();
        $otherStudent = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $admin = User::factory()->admin()->inProgress()->create();
        $inactiveCoach = User::factory()->coach()->graduated()->create();
        $nonMember = User::factory()->student()->inProgress()->create();
        $room = ChatRoom::factory()->create();
        foreach ([$student, $otherStudent, $coach, $admin, $inactiveCoach] as $member) {
            ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $member->id]);
        }
        $message = ChatMessage::factory()->create([
            'chat_room_id' => $room->id,
            'sender_user_id' => $student->id,
        ]);

        app(BusinessNotificationService::class)->chatMessageReceived($message);

        Notification::assertSentTo($coach, BusinessEventNotification::class, function ($notification) use ($room): bool {
            return $notification->notificationType === 'chat_message_received'
                && $notification->targetUrl === route('chat.show', $room, false);
        });
        Notification::assertSentTo($otherStudent, BusinessEventNotification::class);
        $this->assertSentOncePerChannel($coach);
        $this->assertSentOncePerChannel($otherStudent);
        Notification::assertNotSentTo($student, BusinessEventNotification::class);
        Notification::assertNotSentTo($admin, BusinessEventNotification::class);
        Notification::assertNotSentTo($inactiveCoach, BusinessEventNotification::class);
        Notification::assertNotSentTo($nonMember, BusinessEventNotification::class);
    }

    public function test_qa_reply_notifies_only_thread_author_and_skips_self_reply(): void
    {
        Notification::fake();
        $author = User::factory()->student()->inProgress()->create();
        $replyAuthor = User::factory()->coach()->inProgress()->create();
        $thirdParty = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->create(['user_id' => $author->id]);
        $reply = QaReply::factory()->create([
            'qa_thread_id' => $thread->id,
            'user_id' => $replyAuthor->id,
        ]);

        app(BusinessNotificationService::class)->qaReplyReceived($reply);

        $threadUrl = route('qa-board.show', $thread, false);
        Notification::assertSentTo($author, BusinessEventNotification::class, fn ($notification) => $notification->notificationType === 'qa_reply_received'
            && $notification->targetUrl === $threadUrl
            && $notification->toMail($author)->actionUrl === url($threadUrl));
        Notification::assertNotSentTo($replyAuthor, BusinessEventNotification::class);
        Notification::assertNotSentTo($thirdParty, BusinessEventNotification::class);

        $selfReply = QaReply::factory()->create([
            'qa_thread_id' => $thread->id,
            'user_id' => $author->id,
        ]);
        app(BusinessNotificationService::class)->qaReplyReceived($selfReply);
        $this->assertSentOncePerChannel($author);
    }

    public function test_qa_reply_does_not_notify_thread_author_who_is_not_in_progress(): void
    {
        Notification::fake();
        $inactiveAuthor = User::factory()->student()->graduated()->create();
        $replyAuthor = User::factory()->coach()->inProgress()->create();
        $thread = QaThread::factory()->create(['user_id' => $inactiveAuthor->id]);
        $reply = QaReply::factory()->create([
            'qa_thread_id' => $thread->id,
            'user_id' => $replyAuthor->id,
        ]);

        app(BusinessNotificationService::class)->qaReplyReceived($reply);

        Notification::assertNotSentTo($inactiveAuthor, BusinessEventNotification::class);
    }

    public function test_meeting_reservation_notifies_only_assigned_coach_with_meeting_list_link(): void
    {
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $otherCoach = User::factory()->coach()->inProgress()->create();
        $meeting = Meeting::factory()->forCoach($coach)->forStudent($student)->create();

        app(BusinessNotificationService::class)->meetingReserved($meeting);

        Notification::assertSentTo($coach, BusinessEventNotification::class, fn ($notification) => $notification->notificationType === 'meeting_reserved'
            && $notification->toMail($coach)->actionUrl === url(route('coach.meetings.index', [], false)));
        $this->assertSentOncePerChannel($coach);
        Notification::assertNotSentTo($student, BusinessEventNotification::class);
        Notification::assertNotSentTo($otherCoach, BusinessEventNotification::class);

        $inactiveCoach = User::factory()->coach()->graduated()->create();
        $meetingForInactiveCoach = Meeting::factory()->forCoach($inactiveCoach)->forStudent($student)->create();
        app(BusinessNotificationService::class)->meetingReserved($meetingForInactiveCoach);
        Notification::assertNotSentTo($inactiveCoach, BusinessEventNotification::class);
    }

    public function test_meeting_cancellation_notifies_only_the_other_party(): void
    {
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $thirdParty = User::factory()->student()->inProgress()->create();
        $meeting = Meeting::factory()->canceled()->forCoach($coach)->forStudent($student)->create([
            'canceled_by_user_id' => $coach->id,
        ]);

        app(BusinessNotificationService::class)->meetingCanceled($meeting);

        $studentMeetingsUrl = route('meetings.index', [], false);
        Notification::assertSentTo($student, BusinessEventNotification::class, fn ($notification) => $notification->notificationType === 'meeting_canceled'
            && $notification->targetUrl === $studentMeetingsUrl
            && $notification->toMail($student)->actionUrl === url($studentMeetingsUrl));
        $this->assertSentOncePerChannel($student);
        Notification::assertNotSentTo($coach, BusinessEventNotification::class);
        Notification::assertNotSentTo($thirdParty, BusinessEventNotification::class);
    }

    public function test_student_cancellation_notifies_only_the_coach_with_coach_meeting_list_link(): void
    {
        Notification::fake();
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $thirdParty = User::factory()->coach()->inProgress()->create();
        $meeting = Meeting::factory()->canceled()->forCoach($coach)->forStudent($student)->create([
            'canceled_by_user_id' => $student->id,
        ]);

        app(BusinessNotificationService::class)->meetingCanceled($meeting);

        $coachMeetingsUrl = route('coach.meetings.index', [], false);
        Notification::assertSentTo($coach, BusinessEventNotification::class, fn ($notification) => $notification->notificationType === 'meeting_canceled'
            && $notification->targetUrl === $coachMeetingsUrl
            && $notification->toMail($coach)->actionUrl === url($coachMeetingsUrl));
        $this->assertSentOncePerChannel($coach);
        Notification::assertNotSentTo($student, BusinessEventNotification::class);
        Notification::assertNotSentTo($thirdParty, BusinessEventNotification::class);
    }

    public function test_meeting_cancellation_does_not_notify_other_party_who_is_not_in_progress(): void
    {
        Notification::fake();
        $graduatedStudent = User::factory()->student()->graduated()->create();
        $activeCoach = User::factory()->coach()->inProgress()->create();
        $meetingCanceledByCoach = Meeting::factory()->canceled()->forCoach($activeCoach)->forStudent($graduatedStudent)->create([
            'canceled_by_user_id' => $activeCoach->id,
        ]);

        app(BusinessNotificationService::class)->meetingCanceled($meetingCanceledByCoach);
        Notification::assertNotSentTo($graduatedStudent, BusinessEventNotification::class);

        $activeStudent = User::factory()->student()->inProgress()->create();
        $graduatedCoach = User::factory()->coach()->graduated()->create();
        $meetingCanceledByStudent = Meeting::factory()->canceled()->forCoach($graduatedCoach)->forStudent($activeStudent)->create([
            'canceled_by_user_id' => $activeStudent->id,
        ]);

        app(BusinessNotificationService::class)->meetingCanceled($meetingCanceledByStudent);
        Notification::assertNotSentTo($graduatedCoach, BusinessEventNotification::class);
    }

    public function test_chat_continues_notifying_later_recipients_when_first_mail_fails(): void
    {
        $sender = User::factory()->student()->inProgress()->create();
        $first = User::factory()->coach()->inProgress()->create();
        $second = User::factory()->coach()->inProgress()->create();
        $room = ChatRoom::factory()->create();
        foreach ([$sender, $first, $second] as $member) {
            ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $member->id]);
        }
        // DB の取得順に依存せず、最初に失敗する受信者を固定する。
        $room->load(['members' => fn ($query) => $query->orderBy('user_id')]);
        $message = ChatMessage::factory()->create([
            'chat_room_id' => $room->id,
            'sender_user_id' => $sender->id,
        ]);
        $message->setRelation('chatRoom', $room);

        // RuntimeException 以外の Throwable も報告して継続する。
        $exception = new Error('Simulated mail failure for first recipient');
        $this->mock(ExceptionHandler::class)->shouldReceive('report')->once()->with($exception);
        $mailChannel = $this->mock(MailChannel::class);
        $mailChannel->shouldReceive('send')->once()->ordered()
            ->withArgs(function ($notifiable, $notification) use ($first, $second, $room): bool {
                $this->assertSame(1, $first->notifications()->count());
                $this->assertSame(0, $second->notifications()->count());

                return $notifiable->is($first)
                    && $notification instanceof BusinessEventNotification
                    && $notification->notificationType === 'chat_message_received'
                    && $notification->targetUrl === route('chat.show', $room, false);
            })->andThrow($exception);
        $mailChannel->shouldReceive('send')->once()->ordered()
            ->withArgs(function ($notifiable, $notification) use ($second, $room): bool {
                $this->assertSame(1, $second->notifications()->count());

                return $notifiable->is($second)
                    && $notification instanceof BusinessEventNotification
                    && $notification->notificationType === 'chat_message_received'
                    && $notification->targetUrl === route('chat.show', $room, false);
            })->andReturnNull();

        app(BusinessNotificationService::class)->chatMessageReceived($message);

        foreach ([$first, $second] as $recipient) {
            $this->assertSame(1, $recipient->notifications()->count());
            $saved = $recipient->notifications()->sole();
            $this->assertSame('chat_message_received', $saved->data['notification_type']);
            $this->assertSame(route('chat.show', $room, false), $saved->data['url']);
        }
        $this->assertSame(0, $sender->notifications()->count());
    }

    public function test_database_failure_propagates_without_sending_mail(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $meeting = Meeting::factory()->forCoach($coach)->forStudent($student)->create();
        $exception = new QueryException('mysql', 'insert into notifications ...', [], new PDOException('Simulated DB failure'));
        $this->mock(DatabaseChannel::class)->shouldReceive('send')->once()
            ->withArgs(fn ($notifiable, $notification) => $notifiable->is($coach)
                && $notification instanceof BusinessEventNotification)
            ->andThrow($exception);
        $this->mock(MailChannel::class)->shouldNotReceive('send');
        $this->mock(ExceptionHandler::class)->shouldNotReceive('report');

        $this->expectExceptionObject($exception);

        try {
            app(BusinessNotificationService::class)->meetingReserved($meeting);
        } finally {
            $this->assertSame(0, $coach->notifications()->count());
        }
    }

    public function test_notification_class_uses_database_and_mail_channels(): void
    {
        $notification = new BusinessEventNotification('meeting_canceled', 'キャンセル', '本文', '/meetings');
        $notifiable = new \stdClass;
        $databaseData = $notification->toDatabase($notifiable);
        $mailMessage = $notification->toMail($notifiable);

        $this->assertSame(['database', 'mail'], $notification->via($notifiable));
        $this->assertSame([
            'notification_type' => 'meeting_canceled',
            'title' => 'キャンセル',
            'message' => '本文',
            'url' => '/meetings',
        ], $databaseData);
        $this->assertSame('キャンセル', $mailMessage->subject);
        $this->assertSame(['本文'], $mailMessage->introLines);
        $this->assertSame(url('/meetings'), $mailMessage->actionUrl);
    }

    private function assertSentOncePerChannel(User $recipient): void
    {
        // notifyNow をチャネルごとに呼ぶため、Fake には計 2 回記録される。
        Notification::assertSentToTimes($recipient, BusinessEventNotification::class, 2);
        foreach (['database', 'mail'] as $channel) {
            $this->assertCount(1, Notification::sent(
                $recipient,
                BusinessEventNotification::class,
                fn ($notification, $channels) => $channels === [$channel],
            ));
        }
    }
}
